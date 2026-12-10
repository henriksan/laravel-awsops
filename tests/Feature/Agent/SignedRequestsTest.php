<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\Http\Middleware\RequireScope;
use LaravelAwsOps\Agent\Http\Middleware\VerifyAgentSignature;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Signing\SignatureParameters;
use LaravelAwsOps\Tests\Support\AgentSigner;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/** Test-only routes inside the ops-agent group, under ops-agent/v1/test/*. */
$registerAgentTestRoutes = static function (): void {
    Route::prefix('ops-agent/v1/test')->middleware('ops-agent')->group(static function (): void {
        Route::middleware(RequireScope::for(Scope::Read))->group(static function (): void {
            Route::match(['GET', 'POST'], 'echo', static fn (Request $request) => AgentResponse::ok([
                'operator' => AgentCall::of($request)?->operator,
                'method' => $request->getMethod(),
            ]));
            Route::post('act', static fn () => AgentResponse::ok(['done' => true]));
            Route::get('count', static function () {
                config()->set('test.agent_counter', (int) config('test.agent_counter', 0) + 1);

                return AgentResponse::ok([]);
            });
            Route::get('boom', static fn () => throw new RuntimeException(SECRET));
            Route::get('secrets', static fn () => AgentResponse::ok([
                'v' => config('database.connections.testing.password'),
                'n' => ['s' => 'pre '.SECRET.'-db post'],
                SECRET.'-db' => 1,
            ]));
            Route::get('plain', static fn () => response('plain '.SECRET.'-db'));
        });
        Route::middleware(RequireScope::for(Scope::ActCache))->group(static function (): void {
            Route::post('cache', static fn () => AgentResponse::ok(['done' => true]));
        });
    });

    Route::getRoutes()->refreshNameLookups();
};

/** Replace one parameter's value inside the ops member of a Signature-Input header. */
$withParameter = static fn (string $input, string $name, string $value): string => (string) preg_replace('/;'.$name.'=("[^"]*"|\d+)/', ';'.$name.'='.$value, $input);

$flipSignatureByte = static function (string $header): string {
    $member = (string) HttpMessageSignature::signatureMember($header);
    $bytes = (string) HttpMessageSignature::signatureBytes($member);
    $bytes[10] = chr(ord($bytes[10]) ^ 0x01);

    return HttpMessageSignature::signatureHeader($bytes);
};

beforeEach(function () use ($registerAgentTestRoutes): void {
    $this->secondKey = KeyPair::generate();
    $this->bootAgent();
    $registerAgentTestRoutes();
});

/** Boot again with a fresh console key trusted plus the second one; call with ->call($this). */
$bootWithTwoKeys = function () use ($registerAgentTestRoutes): void {
    $key = KeyPair::generate();
    $all = array_map(static fn (Scope $s): string => $s->value, Scope::cases());

    $this->bootAgent(consoleKey: $key, config: ['ops.agent.consoles' => [
        ['public_key' => $key->publicKeyBase64(), 'scopes' => $all],
        ['public_key' => $this->secondKey->publicKeyBase64(), 'scopes' => $all],
    ]]);
    $registerAgentTestRoutes();
};

it('answers a valid signed request', function (): void {
    $response = $this->agentGet('v1/health');

    $response->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['database' => 'ok', 'cache' => 'ok']]);
    $this->assertAgentSigned($response);

    $p = SignatureParameters::parse((string) $response->headers->get('Signature-Input'), 'ops');
    expect($p?->keyId)->toBe(KeyPair::fingerprint($this->agentPublicKey()))
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

/**
 * @return array{0: string, 1: string, 2: array<string, string>, 3: string}
 */
$tamperedRequest = static function (KeyPair $key, KeyPair $secondKey, string $case) use ($withParameter, $flipSignatureByte): array {
    $base = 'http://localhost/ops-agent/v1/';

    switch ($case) {
        case 'none':
            return ['GET', $base.'health', AgentSigner::headers($key, 'GET', $base.'health'), ''];
        case 'path':
            return ['GET', $base.'test/echo', AgentSigner::headers($key, 'GET', $base.'health'), ''];
        case 'query':
            return ['GET', $base.'test/echo?a=2', AgentSigner::headers($key, 'GET', $base.'test/echo?a=1'), ''];
        case 'body, original digest':
            return ['POST', $base.'test/echo', AgentSigner::headers($key, 'POST', $base.'test/echo', '{"a":1}', 'Operator One'), '{"a":2}'];
        case 'body, recomputed digest':
            $headers = AgentSigner::headers($key, 'POST', $base.'test/echo', '{"a":1}', 'Operator One');
            $headers['Content-Digest'] = HttpMessageSignature::contentDigest('{"a":2}');

            return ['POST', $base.'test/echo', $headers, '{"a":2}'];
        case 'created':
            $headers = AgentSigner::headers($key, 'GET', $base.'health', override: ['created' => now()->getTimestamp() - 10]);
            $headers['Signature-Input'] = $withParameter($headers['Signature-Input'], 'created', (string) (now()->getTimestamp() - 9));

            return ['GET', $base.'health', $headers, ''];
        case 'nonce':
            $headers = AgentSigner::headers($key, 'GET', $base.'health');
            $headers['Signature-Input'] = $withParameter($headers['Signature-Input'], 'nonce', '"'.str_repeat('a', 32).'"');

            return ['GET', $base.'health', $headers, ''];
        case 'keyid swapped to the second trusted key':
            $headers = AgentSigner::headers($key, 'GET', $base.'health');
            $headers['Signature-Input'] = $withParameter($headers['Signature-Input'], 'keyid', '"'.$secondKey->keyId().'"');

            return ['GET', $base.'health', $headers, ''];
        case 'unknown keyid':
            $headers = AgentSigner::headers($key, 'GET', $base.'health');
            $headers['Signature-Input'] = $withParameter($headers['Signature-Input'], 'keyid', '"'.hash('sha256', 'nobody').'"');

            return ['GET', $base.'health', $headers, ''];
        case 'untrusted key claiming the trusted keyid':
            return ['GET', $base.'health', AgentSigner::headers(KeyPair::generate(), 'GET', $base.'health', override: ['keyid' => $key->keyId()]), ''];
        case 'signature byte flipped':
            $headers = AgentSigner::headers($key, 'GET', $base.'health');
            $headers['Signature'] = $flipSignatureByte($headers['Signature']);

            return ['GET', $base.'health', $headers, ''];
        case 'method':
            return ['POST', $base.'test/echo', AgentSigner::headers($key, 'GET', $base.'test/echo', '', 'Operator One'), ''];
        case 'authority':
            return ['GET', $base.'health', AgentSigner::headers($key, 'GET', 'http://other.test/ops-agent/v1/health'), ''];
        case 'operator':
            $headers = AgentSigner::headers($key, 'POST', $base.'test/echo', '{}', 'Operator One');
            $headers['Ops-Operator'] = rawurlencode('Someone Else');

            return ['POST', $base.'test/echo', $headers, '{}'];
    }

    throw new RuntimeException("Unknown case {$case}");
};

it('refuses each tampered component with 401', function (string $case) use ($bootWithTwoKeys, $tamperedRequest): void {
    $bootWithTwoKeys->call($this);

    [$method, $url, $headers, $body] = $tamperedRequest($this->consoleKey, $this->secondKey, $case);
    $response = $this->agentSend($method, $url, $headers, $body);

    $response->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
    $this->assertUnsigned($response);
})->with([
    'path', 'query', 'body, original digest', 'body, recomputed digest', 'created', 'nonce',
    'keyid swapped to the second trusted key', 'unknown keyid', 'untrusted key claiming the trusted keyid',
    'signature byte flipped', 'method', 'authority', 'operator',
]);

it('passes the untampered control', function () use ($bootWithTwoKeys, $tamperedRequest): void {
    $bootWithTwoKeys->call($this);

    [$method, $url, $headers, $body] = $tamperedRequest($this->consoleKey, $this->secondKey, 'none');

    $this->agentSend($method, $url, $headers, $body)->assertOk();
});

it('refuses a forwarded-host replay to another member behind a trust-all proxy', function (): void {
    TrustProxies::at('*');

    try {
        $signedFor = 'http://member-a.test/ops-agent/v1/health';
        $headers = AgentSigner::headers($this->consoleKey, 'GET', $signedFor);

        $this->agentSend('GET', $this->agentUrl('v1/health'), $headers, '', ['HTTP_X_FORWARDED_HOST' => 'member-a.test'])
            ->assertStatus(401);

        // Control: the raw Host header decides, so a request signed for this
        // host still passes whatever X-Forwarded-Host claims.
        $url = $this->agentUrl('v1/health');
        $this->agentSend('GET', $url, AgentSigner::headers($this->consoleKey, 'GET', $url), '', ['HTTP_X_FORWARDED_HOST' => 'member-a.test'])
            ->assertOk();
    } finally {
        TrustProxies::flushState();
    }
});

it('refuses a forwarded host that only satisfies the host binding', function (): void {
    $this->bootAgent(config: ['ops.agent.host' => 'member-b.test']);
    TrustProxies::at('*');

    try {
        $signedFor = 'http://member-a.test/ops-agent/v1/health';
        $headers = AgentSigner::headers($this->consoleKey, 'GET', $signedFor);

        $this->agentSend('GET', $signedFor, $headers, '', ['HTTP_X_FORWARDED_HOST' => 'member-b.test'])
            ->assertStatus(401);

        // Control: a request signed for and sent to the bound host passes.
        $url = 'http://member-b.test/ops-agent/v1/health';
        $this->agentSend('GET', $url, AgentSigner::headers($this->consoleKey, 'GET', $url))
            ->assertOk();
    } finally {
        TrustProxies::flushState();
    }
});

it('refuses a replayed nonce', function (): void {
    $url = $this->agentUrl('v1/health');
    $headers = AgentSigner::headers($this->consoleKey, 'GET', $url);

    $this->agentSend('GET', $url, $headers)->assertOk();
    $this->agentSend('GET', $url, $headers)->assertStatus(401);
});

it('refuses a reused nonce in a fresh signature', function (): void {
    $nonce = bin2hex(random_bytes(16));

    $this->agentGet('v1/health', override: ['nonce' => $nonce, 'created' => now()->getTimestamp() - 5])->assertOk();
    $this->agentGet('v1/health', override: ['nonce' => $nonce])->assertStatus(401);
});

it('refuses an expired created', function (): void {
    $this->freezeTime();
    $url = $this->agentUrl('v1/health');
    $first = AgentSigner::headers($this->consoleKey, 'GET', $url);
    $second = AgentSigner::headers($this->consoleKey, 'GET', $url);

    $this->travel(60)->seconds();
    $this->agentSend('GET', $url, $first)->assertOk();

    $this->travel(1)->seconds();
    $this->agentSend('GET', $url, $second)->assertStatus(401);
});

it('refuses a future created', function (): void {
    $this->freezeTime();

    $this->agentGet('v1/health', override: ['created' => now()->getTimestamp() + 1])->assertStatus(401);
});

it('requires every mandated component', function (string $missing): void {
    $components = array_values(array_diff(HttpMessageSignature::RequestComponents, [$missing]));

    $this->agentGet('v1/health', override: ['components' => $components])
        ->assertStatus(401)
        ->assertExactJson(['error' => 'unauthorized']);
})->with(HttpMessageSignature::RequestComponents);

it('refuses unknown components and parameters', function (): void {
    $refused = [
        'x-foo' => ['components' => [...HttpMessageSignature::RequestComponents, '"x-foo"']],
        'alg' => ['alg' => 'rsa-pss-sha512'],
        'tag' => ['tag' => HttpMessageSignature::ResponseTag],
        'short nonce' => ['nonce' => str_repeat('a', 15)],
        'upper-case keyid' => ['keyid' => strtoupper($this->consoleKey->keyId())],
    ];

    foreach ($refused as $label => $override) {
        expect($this->agentGet('v1/health', override: $override)->getStatusCode())->toBe(401, $label);
    }

    $url = $this->agentUrl('v1/health');

    foreach (['Signature', 'Signature-Input', 'Content-Digest'] as $header) {
        $headers = AgentSigner::headers($this->consoleKey, 'GET', $url);
        unset($headers[$header]);

        expect($this->agentSend('GET', $url, $headers)->getStatusCode())->toBe(401, "without {$header}");
    }

    $this->agentGet('v1/health')->assertOk();
});

it('requires a covered operator on POST', function (): void {
    $this->agentPost('v1/test/act', [], operator: null)->assertStatus(401);

    $this->agentPost('v1/test/act', [], override: ['components' => HttpMessageSignature::RequestComponents])->assertStatus(401);

    $this->agentPost('v1/test/act', [], operator: "Eve\0Mallory")->assertStatus(401);

    $this->agentPost('v1/test/echo', [], operator: 'Åsa Öberg')
        ->assertOk()
        ->assertJsonPath('data.operator', 'Åsa Öberg');

    $this->agentPost('v1/test/echo', [], operator: str_repeat('a', 300))
        ->assertOk()
        ->assertJsonPath('data.operator', str_repeat('a', 255));
});

it('trusts two console keys at once', function () use ($bootWithTwoKeys): void {
    $bootWithTwoKeys->call($this);

    $this->agentGet('v1/health')->assertOk();
    $this->agentGet('v1/health', key: $this->secondKey)->assertOk();
});

it('refuses every request with three keys configured', function (): void {
    $keys = [KeyPair::generate(), KeyPair::generate(), KeyPair::generate()];

    $this->bootAgent(consoleKey: $keys[0], config: ['ops.agent.consoles' => array_map(
        static fn (KeyPair $k): array => ['public_key' => $k->publicKeyBase64(), 'scopes' => ['read']],
        $keys,
    )]);
    Log::spy();

    foreach ($keys as $key) {
        $this->agentGet('v1/health', key: $key)->assertStatus(401);
    }

    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'ops.agent.consoles'));
});

it('trusts a paired console key within the cap', function (): void {
    $paired = KeyPair::generate();

    $this->bootAgent(config: ['ops.agent.consoles' => []]);
    app(PairedConsoles::class)->add($paired->publicKey, 'paired', null);

    $response = $this->agentGet('v1/health', key: $paired);
    $response->assertOk();
    $this->assertAgentSigned($response);

    $this->bootAgent(cap: ['apm'], config: ['ops.agent.consoles' => []]);
    app(PairedConsoles::class)->add($paired->publicKey, 'paired', null);

    $this->agentGet('v1/health', key: $paired)->assertStatus(403)->assertJsonPath('state', 'refused');
});

it('trusts one config key and one paired key together', function (): void {
    $paired = KeyPair::generate();
    app(PairedConsoles::class)->add($paired->publicKey, 'paired', null);

    $this->agentGet('v1/health')->assertOk();
    $this->agentGet('v1/health', key: $paired)->assertOk();
});

it('refuses every request with three keys across config and pairing', function (): void {
    $keys = [KeyPair::generate(), KeyPair::generate(), KeyPair::generate()];

    $this->bootAgent(consoleKey: $keys[0], config: ['ops.agent.consoles' => [
        ['public_key' => $keys[0]->publicKeyBase64(), 'scopes' => ['read']],
        ['public_key' => $keys[1]->publicKeyBase64(), 'scopes' => ['read']],
    ]]);
    app(PairedConsoles::class)->add($keys[2]->publicKey, null, null);
    Log::spy();

    foreach ($keys as $key) {
        $this->agentGet('v1/health', key: $key)->assertStatus(401);
    }

    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'ops.agent.consoles'));
});

it('refuses a paired key once it is removed', function (): void {
    $paired = KeyPair::generate();
    app(PairedConsoles::class)->add($paired->publicKey, null, null);

    $this->agentGet('v1/health', key: $paired)->assertOk();

    app(PairedConsoles::class)->remove($paired->keyId());

    $this->agentGet('v1/health', key: $paired)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
});

it('answers 503 when the paired keys cannot be read', function (): void {
    DB::table('ops_settings')->insert(['key' => PairedConsoles::SettingKey, 'value' => 'not-encrypted']);
    Log::spy();

    $response = $this->agentGet('v1/health');

    $response->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
    $this->assertUnsigned($response);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message): bool => str_contains($message, 'paired consoles unavailable'));
});

it('ignores invalid console entries', function (): void {
    $key = KeyPair::generate();

    $this->bootAgent(consoleKey: $key, config: ['ops.agent.consoles' => [
        ['public_key' => '!!not-base64!!', 'scopes' => ['read']],
        'not an array',
        ['public_key' => base64_encode('short'), 'scopes' => ['read']],
        ['public_key' => $key->publicKeyBase64(), 'scopes' => ['read', 'nonsense']],
    ]]);

    $this->agentGet('v1/health')->assertOk();
});

it('trusts nothing by default', function (): void {
    $this->bootAgent(config: ['ops.agent.consoles' => []]);

    $this->agentGet('v1/health')->assertStatus(401);
});

it('answers 503 without its own key pair and runs nothing', function () use ($registerAgentTestRoutes): void {
    $key = KeyPair::generate();
    $this->rebootWith(agent: true, config: [
        'ops.agent.scopes' => ['read'],
        'ops.agent.consoles' => [['public_key' => $key->publicKeyBase64(), 'scopes' => ['read']]],
    ]);
    $this->migrateSettingsTable();
    $registerAgentTestRoutes();

    $response = $this->agentGet('v1/test/count', key: $key);

    $response->assertStatus(503)->assertJsonPath('error', 'not_ready');
    $this->assertUnsigned($response);
    expect(config('test.agent_counter', 0))->toBe(0);
});

it('binds the response to the request', function (): void {
    $other = HttpMessageSignature::signRequest($this->consoleKey, 'GET', $this->agentUrl('v1/health'), '');
    $response = $this->agentGet('v1/health');

    expect((string) $response->headers->get('Signature-Input'))->toContain('"signature";req;key="ops"')
        ->and(AgentSigner::responseSignatureProblem($this->agentPublicKey(), $response, $this->lastRequestSignature()))->toBeNull()
        ->and(AgentSigner::responseSignatureProblem($this->agentPublicKey(), $response, (string) HttpMessageSignature::signatureMember($other['Signature'])))->not->toBeNull();
});

it('replaces a server error before signing', function (): void {
    config()->set('app.debug', true);

    $response = $this->agentGet('v1/test/boom');

    $response->assertStatus(500)->assertExactJson(['error' => 'server_error']);
    $this->assertAgentSigned($response);
    expect($response->getContent())->not->toContain(SECRET);
});

it('needs read for health', function (): void {
    $this->bootAgent(grants: ['apm']);

    $response = $this->agentGet('v1/health');

    $response->assertStatus(403)->assertJsonPath('state', 'refused');
    $this->assertAgentSigned($response);
    expect(AuditEntry::query()->count())->toBe(0);
});

it("lets the agent's cap take read away from health", function (): void {
    $this->bootAgent(cap: ['act:cache']);
    $this->agentGet('v1/health')->assertStatus(403)->assertJsonPath('state', 'refused');

    $this->bootAgent(cap: ['act:cache', 'read']);
    $this->agentGet('v1/health')->assertOk();
});

it('refuses health under the shipped cap', function (): void {
    $this->bootAgent(cap: []);

    $this->agentGet('v1/health')->assertStatus(403)->assertJsonPath('state', 'refused');
});

it('refuses a missing act scope and audits it', function () use ($registerAgentTestRoutes): void {
    $this->bootAgent(grants: ['read']);
    $registerAgentTestRoutes();

    $url = $this->agentUrl('v1/test/cache');
    $nonce = bin2hex(random_bytes(20));
    $headers = AgentSigner::headers($this->consoleKey, 'POST', $url, '{}', 'Operator One', ['nonce' => $nonce]);

    $this->agentSend('POST', $url, $headers, '{}')
        ->assertStatus(403)
        ->assertJsonPath('state', 'refused');

    expect(AuditEntry::query()->count())->toBe(1);

    $row = AuditEntry::query()->sole();
    $raw = json_encode($row->getAttributes());
    $signatureBase64 = substr((string) HttpMessageSignature::signatureMember($headers['Signature']), 1, -1);

    expect($row->action)->toBe('agent.refused')
        ->and($row->status)->toBe('refused')
        ->and($row->user_email)->toBe('Operator One')
        ->and($row->user_id)->toStartWith('agent:')
        ->and($row->details['console_key'])->toBe($this->consoleKey->keyId())
        ->and($row->details['scope'])->toBe('act:cache')
        ->and($row->details['via'])->toBe('agent')
        ->and($raw)->not->toContain($nonce)
        ->and($raw)->not->toContain($signatureBase64)
        ->and($raw)->not->toContain(str_replace('/', '\\/', $signatureBase64));
});

it("lets the agent's cap forbid a granted act scope", function () use ($registerAgentTestRoutes): void {
    $this->bootAgent(cap: ['read'], grants: ['act:cache']);
    $registerAgentTestRoutes();
    $this->agentPost('v1/test/cache', [])->assertStatus(403);

    $this->bootAgent(cap: ['act:cache'], grants: ['act:cache']);
    $registerAgentTestRoutes();
    $this->agentPost('v1/test/cache', [])->assertOk();
});

it('scrubs configured secrets from every answer', function (): void {
    config()->set('database.connections.testing.password', SECRET.'-db');

    $response = $this->agentGet('v1/test/secrets');

    $response->assertOk();
    $this->assertAgentSigned($response);

    $content = (string) $response->getContent();
    expect(substr_count($content, '[redacted]'))->toBe(3)
        ->and($content)->not->toContain(SECRET.'-db');
});

it('scrubs a plain-text answer', function (): void {
    config()->set('database.connections.testing.password', SECRET.'-db');

    $response = $this->agentGet('v1/test/plain');

    $response->assertOk();
    $this->assertAgentSigned($response);
    expect($response->getContent())->toBe('plain [redacted]');
});

it('fails closed when the scrubber cannot run', function (): void {
    app()->bind(SecretScrubber::class, static fn () => throw new RuntimeException(SECRET));

    $response = $this->agentGet('v1/health');

    $response->assertStatus(500)->assertExactJson(['error' => 'server_error']);
    $this->assertAgentSigned($response);
    expect($response->getContent())->not->toContain(SECRET);
});

/** Signed GET v1/health headers with operator Ann and this step-up claim. */
$stepUpGet = function (string $claim, array $override = [], ?string $operator = 'Ann'): array {
    $url = $this->agentUrl('v1/health');

    return [$url, AgentSigner::headers($this->consoleKey, 'GET', $url, '', $operator, $override, $claim)];
};

it('accepts a read with a valid claim', function () use ($stepUpGet): void {
    $this->freezeTime();
    [$url, $headers] = $stepUpGet->call($this, 'totp:'.(now()->getTimestamp() - 10));

    expect($headers['Signature-Input'])->toContain('"ops-operator" "ops-step-up"');

    $response = $this->agentSend('GET', $url, $headers);

    $response->assertOk();
    $this->assertAgentSigned($response);
});

it('refuses an uncovered claim header', function (): void {
    Log::spy();
    $url = $this->agentUrl('v1/health');
    $headers = AgentSigner::headers($this->consoleKey, 'GET', $url, '', 'Ann');
    $headers['Ops-Step-Up'] = 'totp:'.(now()->getTimestamp() - 10);

    $this->agentSend('GET', $url, $headers)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

    Log::shouldHaveReceived('info')->with('ops-agent refused a request: step-up');
});

it('refuses a covered claim whose header was removed', function () use ($stepUpGet): void {
    [$url, $headers] = $stepUpGet->call($this, 'totp:'.(now()->getTimestamp() - 10));
    unset($headers['Ops-Step-Up']);

    $this->agentSend('GET', $url, $headers)->assertStatus(401);
});

it('refuses two Ops-Step-Up headers', function () use ($stepUpGet): void {
    Log::spy();
    $claim = 'totp:'.(now()->getTimestamp() - 10);
    [$url, $headers] = $stepUpGet->call($this, $claim);

    $server = [];
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $request = Request::create($url, 'GET', server: $server);
    $request->headers->set('Ops-Step-Up', [$claim, $claim]);

    $response = app(VerifyAgentSignature::class)->handle($request, static fn () => response('passed'));

    expect($response->getStatusCode())->toBe(401);
    Log::shouldHaveReceived('info')->with('ops-agent refused a request: step-up');

    // Control: the same request with one header passes.
    $control = Request::create($url, 'GET', server: $server);
    $passed = app(VerifyAgentSignature::class)->handle($control, static fn () => response('passed'));

    expect($passed->getContent())->toBe('passed');
});

it('refuses a claim newer than created', function () use ($stepUpGet): void {
    $this->freezeTime();
    $created = now()->getTimestamp();
    [$url, $headers] = $stepUpGet->call($this, 'totp:'.($created + 1), ['created' => $created]);

    $this->agentSend('GET', $url, $headers)->assertStatus(401);
});

it('refuses a claim older than 300 s at created and accepts exactly 300 s', function () use ($stepUpGet): void {
    $this->freezeTime();
    $created = now()->getTimestamp();

    [$url, $old] = $stepUpGet->call($this, 'totp:'.($created - 301), ['created' => $created]);
    $this->agentSend('GET', $url, $old)->assertStatus(401);

    [$url, $edge] = $stepUpGet->call($this, 'totp:'.($created - 300), ['created' => $created]);
    $this->agentSend('GET', $url, $edge)->assertOk();
});

it('refuses a claim without a covered operator', function () use ($stepUpGet): void {
    [$url, $headers] = $stepUpGet->call(
        $this,
        'totp:'.(now()->getTimestamp() - 10),
        ['components' => [...HttpMessageSignature::RequestComponents, HttpMessageSignature::StepUpComponent]],
        null,
    );

    expect($headers)->toHaveKey('Ops-Step-Up')->not->toHaveKey('Ops-Operator');

    $this->agentSend('GET', $url, $headers)->assertStatus(401);
});

it('refuses a tampered claim value', function () use ($stepUpGet): void {
    Log::spy();
    $this->freezeTime();
    $now = now()->getTimestamp();
    [$url, $headers] = $stepUpGet->call($this, 'totp:'.($now - 10));
    $headers['Ops-Step-Up'] = 'totp:'.($now - 11);

    $this->agentSend('GET', $url, $headers)->assertStatus(401);

    Log::shouldHaveReceived('info')->with('ops-agent refused a request: signature');
});

it('still refuses other unknown components next to the step-up', function (): void {
    Log::spy();

    $this->agentGet('v1/health', override: ['components' => [...HttpMessageSignature::RequestComponents, '"x-foo"']])
        ->assertStatus(401);

    Log::shouldHaveReceived('info')->with('ops-agent refused a request: components');
});
