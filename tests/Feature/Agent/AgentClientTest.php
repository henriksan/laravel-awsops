<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\Http\Middleware\RequireScope;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\AgentReply;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/**
 * The agent role is on and trusts this app's own public key as its console
 * key, so the client (signing with the app key) talks to the same app.
 */
beforeEach(function (): void {
    $this->bootAgent();
    config()->set('ops.agent.consoles', [['public_key' => base64_encode($this->agentPublicKey()), 'scopes' => self::allScopes()]]);

    Route::prefix('ops-agent/v1/test')->middleware('ops-agent')->group(static function (): void {
        Route::middleware(RequireScope::for(Scope::Read))->group(static function (): void {
            Route::post('client-echo', static fn (Request $request) => AgentResponse::ok([
                'query' => $request->query(),
                'raw_query' => (string) $request->server->get('QUERY_STRING', ''),
                'body' => json_decode($request->getContent(), true),
                'operator' => AgentCall::of($request)?->operator,
            ]));
        });
    });
    Route::getRoutes()->refreshNameLookups();

    $this->pinned = base64_encode($this->agentPublicKey());
    $this->client = app(AgentClient::class);
});

/** Run $send and return the UntrustedAgentResponse it throws. */
$untrusted = static function (Closure $send): UntrustedAgentResponse {
    try {
        $send();
    } catch (UntrustedAgentResponse $e) {
        return $e;
    }

    throw new RuntimeException('No UntrustedAgentResponse was thrown.');
};

it('round-trips a signed read', function (): void {
    $this->forwardHttpToAgent();

    $reply = $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health');

    expect($reply)->toBeInstanceOf(AgentReply::class)
        ->and($reply->status)->toBe(200)
        ->and($reply->successful())->toBeTrue()
        ->and($reply->state())->toBe('ok')
        ->and($reply->agentKeyId)->toBe(KeyPair::fingerprint($this->agentPublicKey()));
});

it('round-trips a POST with operator and query', function (): void {
    $this->forwardHttpToAgent();

    $reply = $this->client->send(
        'http://localhost/',
        $this->pinned,
        'POST',
        'v1/test/client-echo',
        query: ['since' => '2026-12-03T05:00:00+01:00', 'a b' => 'c&d'],
        json: ['retry' => ['id-1', 'id-2'], 'note' => 'é'],
        operator: 'Åsa Öberg',
    );

    expect($reply->status)->toBe(200)
        ->and($reply->body['data']['raw_query'])->toBe('since=2026-12-03T05%3A00%3A00%2B01%3A00&a%20b=c%26d')
        ->and($reply->body['data']['query']['since'])->toBe('2026-12-03T05:00:00+01:00')
        // PHP turns a space in a query name into an underscore when it parses.
        ->and($reply->body['data']['query']['a_b'])->toBe('c&d')
        ->and($reply->body['data']['body'])->toBe(['retry' => ['id-1', 'id-2'], 'note' => 'é'])
        ->and($reply->body['data']['operator'])->toBe('Åsa Öberg');
});

it('returns a signed refusal as a reply', function (): void {
    config()->set('ops.agent.scopes', ['act:cache']);
    $this->forwardHttpToAgent();

    $reply = $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health');

    expect($reply->status)->toBe(403)
        ->and($reply->successful())->toBeFalse()
        ->and($reply->state())->toBe('refused');
});

it('rejects a tampered body', function () use ($untrusted): void {
    $this->forwardHttpToAgent(static fn (array $a): array => [$a[0].' ', $a[1], $a[2]]);

    $e = $untrusted(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'));

    expect($e->reason)->toBe('digest mismatch')
        ->and($e->status)->toBe(200)
        ->and($e->getMessage())->toBe("The agent's answer was not trusted (digest mismatch).");
});

it('rejects a tampered body with a matching digest', function () use ($untrusted): void {
    $this->forwardHttpToAgent(static function (array $a): array {
        $content = '{"state":"ok","forged":true}';
        $a[2]['content-digest'] = [HttpMessageSignature::contentDigest($content)];

        return [$content, $a[1], $a[2]];
    });

    $e = $untrusted(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'));

    expect($e->reason)->toBe('bad signature');
});

it('rejects the wrong pinned key', function () use ($untrusted): void {
    $this->forwardHttpToAgent();

    $e = $untrusted(fn () => $this->client->send('http://localhost', KeyPair::generate()->publicKeyBase64(), 'GET', 'v1/health'));

    expect($e->reason)->toBe('wrong key');
});

it('rejects a response for another request', function () use ($untrusted): void {
    $captured = null;
    $this->forwardHttpToAgent(static function (array $a) use (&$captured): array {
        return $captured ??= $a;
    });

    $first = $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health');
    expect($first->status)->toBe(200);

    // Request B gets the answer signed for request A: same key, fresh, same body.
    $e = $untrusted(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'));

    expect($e)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($e->reason)->toBe('bad signature');
    Http::assertSentCount(2);
});

it('rejects a stale response', function () use ($untrusted): void {
    $this->forwardHttpToAgent(function (array $a): array {
        $this->travel(61)->seconds();

        return $a;
    });

    $e = $untrusted(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'));

    expect($e->reason)->toBe('stale');
});

it('rejects unsigned refusals', function () use ($untrusted): void {
    config()->set('ops.agent.consoles', []);
    $this->forwardHttpToAgent();

    $e = $untrusted(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'));

    expect($e->status)->toBe(401)
        ->and($e->reason)->toBe('unsigned');
});

it('follows no redirect', function () use ($untrusted): void {
    Http::fake([
        'localhost/*' => Http::response('', 302, ['Location' => 'http://evil.test/ops-agent/v1/health']),
        'evil.test/*' => Http::response('{"state":"ok"}', 200),
    ]);

    $e = $untrusted(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'));

    expect($e->status)->toBe(302);
    Http::assertSentCount(1);
    Http::assertNotSent(static fn (ClientRequest $request): bool => str_contains($request->url(), 'evil.test'));
});

it('refuses bad input before sending', function (string $baseUrl, string $pinned, string $method, string $path): void {
    Http::fake();
    $pinned = $pinned === 'agent' ? $this->pinned : $pinned;

    expect(fn () => $this->client->send($baseUrl, $pinned, $method, $path))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'ftp URL' => ['ftp://localhost', 'agent', 'GET', 'v1/health'],
    'no host' => ['http://', 'agent', 'GET', 'v1/health'],
    'path ../x' => ['http://localhost', 'agent', 'GET', '../x'],
    'path v1/../x' => ['http://localhost', 'agent', 'GET', 'v1/../x'],
    '31-byte key' => ['http://localhost', base64_encode(str_repeat('k', 31)), 'GET', 'v1/health'],
    'method DELETE' => ['http://localhost', 'agent', 'DELETE', 'v1/health'],
]);

it('needs this app\'s key', function (): void {
    Http::fake();
    app(SettingsStore::class)->forget(AppKeys::SettingKey);

    expect(fn () => $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health'))
        ->toThrow(RuntimeException::class, 'ops:keys');
    Http::assertNothingSent();
});

/*
 * Pairing: each case sets ops.agent.consoles first (to [] unless it tests a
 * refusal), so this app's own key pairs with itself.
 */

/** Re-sign a tampered answer with $key, bound to $request's signature, as the agent would. */
$resign = static function (KeyPair $key, string $content, int $status, array $headers, ClientRequest $request): array {
    $member = (string) HttpMessageSignature::signatureMember($request->header('Signature')[0]);
    $signed = HttpMessageSignature::signResponse($key, $status, $content, $member, now()->getTimestamp());
    $headers['content-digest'] = [$signed['Content-Digest']];
    $headers['signature-input'] = [$signed['Signature-Input']];
    $headers['signature'] = [$signed['Signature']];

    return [$content, $status, $headers];
};

it('pairs and pins the key the answer is signed with', function (): void {
    config()->set('ops.agent.consoles', []);
    $this->forwardHttpToAgent();
    $code = $this->issuePairingCode();
    $own = KeyPair::fingerprint($this->agentPublicKey());

    $reply = $this->client->pair('http://localhost', $code, 'Ops One');

    expect($reply->status)->toBe(200)
        ->and($reply->agentKeyId)->toBe($own)
        ->and($reply->body['data']['console_key_id'])->toBe($own)
        ->and(app(PairedConsoles::class)->find($own)?->operator)->toBe('Ops One');
});

it('sends the code and its own public key in the signed body', function (): void {
    config()->set('ops.agent.consoles', []);
    $this->forwardHttpToAgent();
    $code = $this->issuePairingCode();

    $this->client->pair('http://localhost', $code, 'Ops One');

    $own = KeyPair::fingerprint($this->agentPublicKey());

    Http::assertSent(function (ClientRequest $request) use ($code, $own): bool {
        $body = json_decode($request->body(), true);

        foreach ($request->headers() as $values) {
            foreach ($values as $value) {
                expect(str_contains((string) $value, $code))->toBeFalse();
            }
        }

        return $request->method() === 'POST'
            && $request->url() === 'http://localhost/ops-agent/v1/pair'
            && $body['code'] === $code
            && $body['console_public_key'] === base64_encode($this->agentPublicKey())
            && str_contains($request->header('Signature-Input')[0], 'keyid="'.$own.'"')
            && $request->header('Ops-Operator')[0] === 'Ops%20One';
    });
});

it('returns a signed pairing refusal as a reply', function (): void {
    // Three config keys (none of them this app's: a config entry holding this
    // app's own public key would make the scrubber mask it in the answer)
    // make the agent misconfigured, so the accepted code gets a signed 409.
    config()->set('ops.agent.consoles', array_map(
        static fn (): array => ['public_key' => KeyPair::generate()->publicKeyBase64(), 'scopes' => self::allScopes()],
        range(1, 3),
    ));
    $this->forwardHttpToAgent();
    $code = $this->issuePairingCode();

    $reply = $this->client->pair('http://localhost', $code, 'Ops One');

    expect($reply->status)->toBe(409)
        ->and($reply->state())->toBe('refused')
        ->and((string) $reply->body['message'])->toContain('ops.agent.consoles');
});

it('throws Unsigned with the status for a refused code', function () use ($untrusted): void {
    config()->set('ops.agent.consoles', []);
    $this->forwardHttpToAgent();
    $this->issuePairingCode();

    $e = $untrusted(fn () => $this->client->pair('http://localhost', 'WRONG-CODE0', 'Ops One'));

    expect($e->reason)->toBe('unsigned')
        ->and($e->status)->toBe(403);
});

it('throws WrongKey when the answer names another key than the one that signed it', function () use ($untrusted): void {
    config()->set('ops.agent.consoles', []);
    $this->forwardHttpToAgent(static function (array $a): array {
        $body = json_decode($a[0], true);
        $body['data']['public_key'] = KeyPair::generate()->publicKeyBase64();

        return [(string) json_encode($body), $a[1], $a[2]];
    });
    $code = $this->issuePairingCode();

    $e = $untrusted(fn () => $this->client->pair('http://localhost', $code, 'Ops One'));

    expect($e->reason)->toBe('wrong key');
});

it('throws UnexpectedAnswer when the answer names no key', function () use ($untrusted): void {
    config()->set('ops.agent.consoles', []);
    $this->forwardHttpToAgent(static function (array $a): array {
        $body = json_decode($a[0], true);
        unset($body['data']['public_key']);

        return [(string) json_encode($body), $a[1], $a[2]];
    });
    $code = $this->issuePairingCode();

    $e = $untrusted(fn () => $this->client->pair('http://localhost', $code, 'Ops One'));

    expect($e->reason)->toBe('unexpected answer');
});

it('throws UnexpectedAnswer when the answer pinned another console key', function () use ($untrusted, $resign): void {
    config()->set('ops.agent.consoles', []);
    $own = app(AppKeys::class)->current();
    $this->forwardHttpToAgent(static function (array $a, ClientRequest $request) use ($own, $resign): array {
        $body = json_decode($a[0], true);
        $body['data']['console_key_id'] = KeyPair::generate()->keyId();

        return $resign($own, (string) json_encode($body), $a[1], $a[2], $request);
    });
    $code = $this->issuePairingCode();

    $e = $untrusted(fn () => $this->client->pair('http://localhost', $code, 'Ops One'));

    expect($e->reason)->toBe('unexpected answer')
        ->and($e->status)->toBe(200);
});

it('refuses a bad pairing base URL before sending', function (string $baseUrl): void {
    Http::fake();

    expect(fn () => $this->client->pair($baseUrl, 'ABCDE-FGHJK', 'Ops One'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'ftp URL' => ['ftp://member.test'],
    'no host' => ['https://'],
]);

it('does not follow a redirect when pairing', function () use ($untrusted): void {
    Http::fake([
        'member.test/*' => Http::response('', 302, ['Location' => 'http://evil.test/ops-agent/v1/pair']),
        'evil.test/*' => Http::response('{"state":"ok"}', 200),
    ]);

    $e = $untrusted(fn () => $this->client->pair('https://member.test', 'ABCDE-FGHJK', 'Ops One'));

    expect($e->reason)->toBe('unsigned')
        ->and($e->status)->toBe(302);
    Http::assertSentCount(1);
});

it('sends a step-up claim covered by the signature', function (): void {
    $this->forwardHttpToAgent();
    $claim = 'totp:'.(now()->getTimestamp() - 10);

    $reply = $this->client->send('http://localhost', $this->pinned, 'POST', 'v1/test/client-echo', json: [], operator: 'Ann', stepUp: $claim);

    expect($reply->status)->toBe(200)
        ->and($reply->body['data']['operator'])->toBe('Ann');

    Http::assertSent(static fn (ClientRequest $request): bool => $request->header('Ops-Step-Up') === [$claim]
        && str_contains($request->header('Signature-Input')[0], '"ops-operator" "ops-step-up"'));
});

it('refuses a malformed step-up claim and sends nothing', function (): void {
    Http::fake();

    expect(fn () => $this->client->send('http://localhost', $this->pinned, 'POST', 'v1/test/client-echo', json: [], operator: 'Ann', stepUp: 'bad'))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

/*
 * Transport: prepare, dispatch and receive, and the request options.
 */

it('sets the timeout and the connect timeout on send()', function (): void {
    $seen = [];
    Http::fake(static function (ClientRequest $request, array $options) use (&$seen) {
        $seen[] = $options;

        return Http::response('{}', 500);
    });

    try {
        $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health');
    } catch (UntrustedAgentResponse) {
    }

    try {
        $this->client->send('http://localhost', $this->pinned, 'GET', 'v1/health', timeout: 2);
    } catch (UntrustedAgentResponse) {
    }

    expect($seen)->toHaveCount(2)
        ->and($seen[0]['timeout'])->toBe(10)
        ->and($seen[0]['connect_timeout'])->toBe(10)
        ->and($seen[1]['timeout'])->toBe(2)
        ->and($seen[1]['connect_timeout'])->toBe(2);
});

it('answers the same through prepare(), dispatch() and receive() as through send()', function (): void {
    $this->forwardHttpToAgent();

    $sent = $this->client->send('http://localhost', $this->pinned, 'POST', 'v1/test/client-echo', json: ['a' => 1], operator: 'Ann');

    $prepared = $this->client->prepare('http://localhost', $this->pinned, 'POST', 'v1/test/client-echo', json: ['a' => 1], operator: 'Ann');
    $response = $this->client->dispatch(Http::createPendingRequest(), $prepared, 2);
    $received = $this->client->receive($prepared, $response);

    expect($received->status)->toBe($sent->status)
        ->and($received->body)->toBe($sent->body)
        ->and($received->agentKeyId)->toBe($sent->agentKeyId)
        ->and($prepared->agentKeyId)->toBe(KeyPair::fingerprint($this->agentPublicKey()));
});

it('refuses in prepare() before sending', function (string $pinned, string $method, string $path): void {
    Http::fake();
    $pinned = $pinned === 'agent' ? $this->pinned : $pinned;

    expect(fn () => $this->client->prepare('http://localhost', $pinned, $method, $path))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'path v1/../x' => ['agent', 'GET', 'v1/../x'],
    'method PUT' => ['agent', 'PUT', 'v1/health'],
    'bad pinned key' => ['not-a-key', 'GET', 'v1/health'],
]);

it('rejects a tampered body in receive() as send() does', function () use ($untrusted): void {
    $this->forwardHttpToAgent(static fn (array $a): array => [$a[0].' ', $a[1], $a[2]]);

    $prepared = $this->client->prepare('http://localhost', $this->pinned, 'GET', 'v1/health');
    $response = $this->client->dispatch(Http::createPendingRequest(), $prepared, 2);

    $e = $untrusted(fn () => $this->client->receive($prepared, $response));

    expect($e->reason)->toBe(UntrustedAgentResponse::DigestMismatch);
});

it('keeps the 10 second timeout when pairing', function (): void {
    $seen = [];
    Http::fake(static function (ClientRequest $request, array $options) use (&$seen) {
        $seen[] = $options;

        return Http::response('', 401);
    });

    try {
        $this->client->pair('https://member.test', 'ABCDE-FGHJK', 'Ops One');
    } catch (UntrustedAgentResponse) {
    }

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['timeout'])->toBe(10)
        ->and($seen[0]['connect_timeout'])->toBe(10);
});
