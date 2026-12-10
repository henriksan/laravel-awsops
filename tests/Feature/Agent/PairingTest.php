<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use LaravelAwsOps\Agent\Http\Controllers\PairingController;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodeCheck;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\AgentSigner;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/*
 * The member's pair endpoint (a console key that proves itself plus a
 * one-time code) and the key-management endpoints a paired key may use on
 * itself: rotate, retire and unpair.
 */

beforeEach(function (): void {
    $this->bootAgent(config: ['ops.agent.consoles' => []]);
});

$audits = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value);

$codeRefusedBody = static fn (): string => (string) json_encode(['state' => 'refused', 'message' => PairingController::CodeRefused]);

/** Pair a fresh key with a fresh code; the key. Called with ->call($this). */
$pairNew = function (?KeyPair $key = null): KeyPair {
    $key ??= KeyPair::generate();
    $this->agentPair($key, $this->issuePairingCode())->assertOk();

    return $key;
};

/** Boot with one config key C (every scope) and no paired key; C. Called with ->call($this). */
$withConfigKey = function (): KeyPair {
    return $this->bootAgent();
};

it('pairs with a valid code and answers signed with this app\'s key', function (): void {
    $key = KeyPair::generate();
    $response = $this->agentPair($key, $this->issuePairingCode());

    $response->assertOk();
    $this->assertAgentSigned($response);
    $own = app(AppKeys::class)->current();

    expect($response->json('data.key_id'))->toBe($own->keyId())
        ->and($response->json('data.public_key'))->toBe($own->publicKeyBase64())
        ->and($response->json('data.console_key_id'))->toBe($key->keyId())
        ->and($response->json('data.environment'))->toBe('testing');

    $paired = app(PairedConsoles::class)->find($key->keyId());

    expect($paired)->not->toBeNull()
        ->and($paired->label)->toBe('Test console')
        ->and($paired->operator)->toBe('Operator One');
});

it('trusts the paired key for later signed requests', function () use ($pairNew): void {
    $key = $pairNew->call($this);

    $response = $this->agentGet('v1/health', $key);

    $response->assertOk();
    $this->assertAgentSigned($response);
});

it('pairs under the shipped empty cap, but the paired key can read nothing', function () use ($pairNew): void {
    $this->bootAgent(cap: [], config: ['ops.agent.consoles' => []]);

    $key = $pairNew->call($this);

    $this->agentGet('v1/health', $key)->assertStatus(403);
});

it('refuses a wrong, expired, reused or missing code with one unsigned answer', function (string $case) use ($codeRefusedBody): void {
    $key = KeyPair::generate();

    $response = match ($case) {
        'wrong' => (function () use ($key) {
            $this->issuePairingCode();

            return $this->agentPair($key, 'ZZZZZ-ZZZZZ');
        })(),
        'expired' => (function () use ($key) {
            $code = $this->issuePairingCode();
            $this->travel(600)->seconds();

            return $this->agentPair($key, $code);
        })(),
        'reused' => (function () use ($key) {
            $code = $this->issuePairingCode();
            $this->agentPair(KeyPair::generate(), $code)->assertOk();
            app(PairedConsoles::class)->remove(app(PairedConsoles::class)->all()[0]->keyId);

            return $this->agentPair($key, $code);
        })(),
        'missing' => $this->agentPair($key, 'ABCDE-FGHJK'),
    };

    $response->assertStatus(403);
    $this->assertUnsigned($response);

    expect((string) $response->baseResponse->getContent())->toBe($codeRefusedBody())
        ->and(app(PairedConsoles::class)->all())->toBe([]);
})->with(['wrong', 'expired', 'reused', 'missing']);

it('burns the code after five wrong tries', function () use ($codeRefusedBody): void {
    $code = $this->issuePairingCode();
    $key = KeyPair::generate();

    for ($i = 0; $i < PairingCodes::MaxFailures; $i++) {
        $this->agentPair($key, 'ZZZZZ-ZZZZZ')->assertStatus(403);
    }

    $response = $this->agentPair($key, $code)->assertStatus(403);

    expect((string) $response->baseResponse->getContent())->toBe($codeRefusedBody())
        ->and(app(PairedConsoles::class)->all())->toBe([]);
});

it('refuses a code whose single use another request already claimed', function () use ($codeRefusedBody): void {
    $code = $this->issuePairingCode();
    Cache::store(config('ops.agent.cache_store'))->add(
        PairingCodes::MarkerPrefix.hash('sha256', PairingCodes::normalize($code)),
        true,
        PairingCodes::TtlSeconds,
    );

    $response = $this->agentPair(KeyPair::generate(), $code)->assertStatus(403);
    $this->assertUnsigned($response);

    expect((string) $response->baseResponse->getContent())->toBe($codeRefusedBody())
        ->and(app(PairedConsoles::class)->all())->toBe([]);
});

it('refuses a signature key that is not the key in the body', function (): void {
    $code = $this->issuePairingCode();
    $a = KeyPair::generate();
    $b = KeyPair::generate();

    $response = $this->agentPair($b, $code, ['console_public_key' => $a->publicKeyBase64()]);

    $response->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
    $this->assertUnsigned($response);

    expect(app(PairingCodes::class)->consume($code))->toBe(PairingCodeCheck::Accepted)
        ->and(app(PairedConsoles::class)->all())->toBe([]);
});

it('refuses a signature made by another key than the one it names', function (): void {
    $code = $this->issuePairingCode();
    $a = KeyPair::generate();
    $b = KeyPair::generate();

    $response = $this->agentPair($b, $code, ['console_public_key' => $a->publicKeyBase64()], override: ['keyid' => $a->keyId()]);

    $response->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

    expect(app(PairingCodes::class)->consume($code))->toBe(PairingCodeCheck::Accepted);
});

it('refuses an unsigned pair request, a replayed one and one without an operator', function (): void {
    $code = $this->issuePairingCode();
    $key = KeyPair::generate();

    $this->postJson('/ops-agent/v1/pair', ['code' => $code, 'console_public_key' => $key->publicKeyBase64()])
        ->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

    // A signed request with a wrong code, then the very same bytes again.
    $url = $this->agentUrl('v1/pair');
    $body = (string) json_encode(['code' => 'ZZZZZ-ZZZZZ', 'console_public_key' => $key->publicKeyBase64()]);
    $headers = AgentSigner::headers($key, 'POST', $url, $body, 'Operator One');
    $this->agentSend('POST', $url, $headers, $body)->assertStatus(403);
    $this->agentSend('POST', $url, $headers, $body)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

    $this->agentPair($key, $code, operator: null)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

    expect(app(PairingCodes::class)->consume($code))->toBe(PairingCodeCheck::Accepted)
        ->and(app(PairedConsoles::class)->all())->toBe([]);
});

it('refuses a console key already trusted through config, after taking the code', function () use ($withConfigKey): void {
    $config = $withConfigKey->call($this);
    $code = $this->issuePairingCode();

    $response = $this->agentPair($config, $code);

    $response->assertStatus(409)->assertJsonPath('state', 'refused');
    $this->assertAgentSigned($response);

    expect($response->json('message'))->toContain('already trusted through ops.agent.consoles')
        ->and($response->json('data.key_id'))->toBe(app(AppKeys::class)->current()->keyId());

    $this->agentPair($config, $code)->assertStatus(403);

    expect(app(PairedConsoles::class)->find($config->keyId()))->toBeNull();
});

it('refuses a third console key', function () use ($withConfigKey, $pairNew): void {
    $withConfigKey->call($this);
    $pairNew->call($this);

    $third = KeyPair::generate();
    $response = $this->agentPair($third, $this->issuePairingCode());

    $response->assertStatus(409);
    $this->assertAgentSigned($response);

    expect($response->json('message'))->toContain('already trusts two console keys')
        ->and(app(PairedConsoles::class)->find($third->keyId()))->toBeNull();
});

it('pairs the same key again with a new code without a second entry', function () use ($pairNew): void {
    $key = $pairNew->call($this);

    $this->agentPair($key, $this->issuePairingCode(), ['console_name' => 'Renamed console'])->assertOk();

    $all = app(PairedConsoles::class)->all();

    expect($all)->toHaveCount(1)
        ->and($all[0]->label)->toBe('Renamed console');
});

it('audits a pairing and a refused attempt on this app, never the code', function () use ($audits): void {
    $code = $this->issuePairingCode();
    $key = KeyPair::generate();

    $this->agentPair($key, 'ZZZZZ-ZZZZZ')->assertStatus(403);
    $this->agentPair($key, $code)->assertOk();

    $refused = $audits(AuditAction::AgentPairRefused)->sole();
    $paired = $audits(AuditAction::AgentPaired)->sole();

    expect($refused->user_id)->toMatch('/^agent:[0-9a-f]{32}\z/')
        ->and($refused->details['reason'])->toBe('wrong code')
        ->and($refused->status)->toBe('refused')
        ->and($paired->status)->toBe('succeeded')
        ->and($paired->user_email)->toBe('Operator One')
        ->and($paired->target)->toBe($key->keyId());

    $normalized = PairingCodes::normalize($code);

    foreach (AuditEntry::query()->get() as $row) {
        $raw = (string) json_encode($row->getAttributes());

        expect($raw)->not->toContain($code)->not->toContain($normalized);
    }
});

it('never writes the code to the log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $code = $this->issuePairingCode();
    $key = KeyPair::generate();

    $this->agentPair($key, 'ZZZZZ-ZZZZZ')->assertStatus(403);
    $this->agentPair($key, $code)->assertOk();

    $normalized = PairingCodes::normalize($code);

    foreach ($logged as $message) {
        expect($message)->not->toContain($code)->not->toContain($normalized);
    }
});

it('keeps the pair route behind the network allow-list', function (): void {
    config()->set('ops.agent.allowed_ips', ['10.0.0.0/8']);

    $this->agentPair(KeyPair::generate(), $this->issuePairingCode())->assertNotFound();
});

it('introduces a successor key so both keys are trusted', function () use ($pairNew, $audits): void {
    $k = $pairNew->call($this);
    $n = KeyPair::generate();

    $response = $this->agentPost('v1/pairing/rotate', ['public_key' => $n->publicKeyBase64()], key: $k);

    $response->assertOk()
        ->assertJsonPath('data.console_key_id', $n->keyId())
        ->assertJsonPath('data.replaces', $k->keyId());
    $this->assertAgentSigned($response);

    $this->agentGet('v1/health', $k)->assertOk();
    $this->agentGet('v1/health', $n)->assertOk();

    $row = $audits(AuditAction::AgentConsoleKeyRotated)->sole();

    expect($row->status)->toBe('succeeded')
        ->and($row->target)->toBe($n->keyId());
});

it('is idempotent for the same successor', function () use ($pairNew): void {
    $k = $pairNew->call($this);
    $n = KeyPair::generate();

    $this->agentPost('v1/pairing/rotate', ['public_key' => $n->publicKeyBase64()], key: $k)->assertOk();
    $this->agentPost('v1/pairing/rotate', ['public_key' => $n->publicKeyBase64()], key: $k)->assertOk();

    expect(app(PairedConsoles::class)->all())->toHaveCount(2);
});

it('refuses a successor equal to the caller or not a key', function () use ($pairNew, $audits): void {
    $k = $pairNew->call($this);

    $this->agentPost('v1/pairing/rotate', ['public_key' => $k->publicKeyBase64()], key: $k)
        ->assertStatus(422)->assertJsonPath('message', 'The new key must differ from the key that signs this request.');
    $this->agentPost('v1/pairing/rotate', ['public_key' => 'abc'], key: $k)
        ->assertStatus(422)->assertJsonPath('message', 'public_key must be the base64 of a 32-byte Ed25519 public key.');

    expect($audits(AuditAction::AgentConsoleKeyRotated)->pluck('status')->all())->toBe(['refused', 'refused'])
        ->and(app(PairedConsoles::class)->all())->toHaveCount(1);
});

it('refuses a successor that would make a third key', function () use ($withConfigKey, $pairNew): void {
    $withConfigKey->call($this);
    $k = $pairNew->call($this);
    $n = KeyPair::generate();

    $this->agentPost('v1/pairing/rotate', ['public_key' => $n->publicKeyBase64()], key: $k)
        ->assertStatus(409)->assertJsonPath('message', 'This app would trust more than two console keys; unpair one first.');

    $this->agentGet('v1/health', $n)->assertStatus(401);
    expect(app(PairedConsoles::class)->find($n->keyId()))->toBeNull();
});

it('refuses a config key on the key-management routes and audits it', function () use ($withConfigKey, $audits): void {
    $config = $withConfigKey->call($this);
    $n = KeyPair::generate();

    foreach (['rotate', 'retire', 'unpair'] as $route) {
        $this->agentPost("v1/pairing/{$route}", ['public_key' => $n->publicKeyBase64()], key: $config)
            ->assertStatus(403)
            ->assertJsonPath('message', 'This console key is set in ops.agent.consoles; it can only be changed there.');
    }

    $rows = $audits(AuditAction::AgentRefused)->get();

    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('details')->pluck('reason')->unique()->all())->toBe(['not a paired key'])
        ->and(app(PairedConsoles::class)->all())->toBe([]);
});

it('drops the replaced key once the successor asks', function () use ($pairNew, $audits): void {
    $k = $pairNew->call($this);
    $n = KeyPair::generate();
    $this->agentPost('v1/pairing/rotate', ['public_key' => $n->publicKeyBase64()], key: $k)->assertOk();

    $response = $this->agentPost('v1/pairing/retire', [], key: $n);

    $response->assertOk()->assertJsonPath('data.retired', $k->keyId());
    $this->assertAgentSigned($response);

    $this->agentGet('v1/health', $k)->assertStatus(401);
    $this->agentGet('v1/health', $n)->assertOk();

    $row = $audits(AuditAction::AgentConsoleKeyRetired)->sole();

    expect($row->target)->toBe($k->keyId())
        ->and($row->status)->toBe('succeeded');
});

it('answers ok with nothing to retire', function () use ($pairNew, $audits): void {
    $k = $pairNew->call($this);

    $this->agentPost('v1/pairing/retire', [], key: $k)->assertOk()->assertJsonPath('data.retired', null);

    expect($audits(AuditAction::AgentConsoleKeyRetired)->count())->toBe(0);
});

it('stops trusting the calling key and its successor', function () use ($pairNew, $audits): void {
    $k = $pairNew->call($this);
    $n = KeyPair::generate();
    $this->agentPost('v1/pairing/rotate', ['public_key' => $n->publicKeyBase64()], key: $k)->assertOk();

    $response = $this->agentPost('v1/pairing/unpair', [], key: $k);

    $expected = [$k->keyId(), $n->keyId()];
    sort($expected);

    $response->assertOk()->assertJsonPath('data.unpaired', $expected);
    $this->assertAgentSigned($response);

    $this->agentGet('v1/health', $k)->assertStatus(401);
    $this->agentGet('v1/health', $n)->assertStatus(401);

    $row = $audits(AuditAction::AgentUnpaired)->sole();

    expect($row->target)->toBe($k->keyId())
        ->and($row->details['removed'])->toBe($expected);
});

it('never masks the public key in a pair answer', function (): void {
    $this->setOpsEnv('ACME_API_TOKEN', 'planted-token-'.bin2hex(random_bytes(8)));

    $response = $this->agentPair(KeyPair::generate(), $this->issuePairingCode());

    $response->assertOk();

    expect($response->json('data.public_key'))->toBe(app(AppKeys::class)->current()->publicKeyBase64())
        ->and((string) $response->baseResponse->getContent())->not->toContain(SecretScrubber::Mask);
});
