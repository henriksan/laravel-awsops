<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodeCheck;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Agent\TrustedConsoles;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Signing\KeyPair;

beforeEach(function (): void {
    $this->rebootWith(agent: true);
    $this->migrateSettingsTable();
    $this->freezeTime();
});

/** Store a raw consoles list as the setting. */
$storeConsoles = static function (array $consoles): void {
    app(SettingsStore::class)->set(PairedConsoles::SettingKey, (string) json_encode(['consoles' => $consoles]));
};

/** @return array{hash: string, expires_at: int, failures: int} */
$codeRecord = static fn (): array => json_decode((string) app(SettingsStore::class)->get(PairingCodes::SettingKey), true);

it('stores, finds and lists a paired console key', function (): void {
    $key = KeyPair::generate();
    $paired = app(PairedConsoles::class);

    $added = $paired->add($key->publicKey, 'Main console', 'Åsa Öberg');
    $all = $paired->all();
    $found = $paired->find($key->keyId());

    expect($added->keyId)->toBe(KeyPair::fingerprint($key->publicKey))
        ->and($all)->toHaveCount(1)
        ->and($found)->not->toBeNull()
        ->and($found->keyId)->toBe($key->keyId())
        ->and($found->publicKey)->toBe($key->publicKey)
        ->and($found->label)->toBe('Main console')
        ->and($found->operator)->toBe('Åsa Öberg')
        ->and($found->pairedAt->getTimestamp())->toBe(now()->getTimestamp())
        ->and($found->replaces)->toBeNull()
        ->and($all[0]->keyId)->toBe($key->keyId());
});

it('refreshes an existing entry instead of adding a second', function (): void {
    $first = KeyPair::generate();
    $second = KeyPair::generate();
    $paired = app(PairedConsoles::class);

    $paired->add($first->publicKey, 'old', null);
    $paired->add($second->publicKey, 'other', null);
    $paired->add($first->publicKey, 'new', null);

    $all = $paired->all();

    expect($all)->toHaveCount(2)
        ->and($all[0]->keyId)->toBe($first->keyId())
        ->and($all[0]->label)->toBe('new')
        ->and($all[1]->keyId)->toBe($second->keyId());
});

it('cleans the label and cuts the operator', function (): void {
    $paired = app(PairedConsoles::class);

    $entry = $paired->add(KeyPair::generate()->publicKey, "  a\x07b\n".str_repeat('x', 200), str_repeat('o', 300));
    $empty = $paired->add(KeyPair::generate()->publicKey, " \x01 ", null);

    expect($entry->label)->toBe('ab'.str_repeat('x', 98))
        ->and(mb_strlen((string) $entry->operator))->toBe(255)
        ->and($empty->label)->toBeNull();
});

it('removes a key with its successor and the key it replaces', function (): void {
    $a = KeyPair::generate();
    $b = KeyPair::generate();
    $c = KeyPair::generate();
    $paired = app(PairedConsoles::class);

    $paired->add($a->publicKey, 'A', null);
    $paired->add($b->publicKey, 'B', null, $a->keyId());
    $paired->add($c->publicKey, 'C', null, $b->keyId());

    $expected = [$a->keyId(), $b->keyId(), $c->keyId()];
    sort($expected);

    expect($paired->remove($b->keyId()))->toBe($expected)
        ->and($paired->all())->toBe([]);
});

it('retires the key a successor replaces and clears the link', function (): void {
    $a = KeyPair::generate();
    $b = KeyPair::generate();
    $paired = app(PairedConsoles::class);

    $paired->add($a->publicKey, 'A', null);
    $paired->add($b->publicKey, 'B', null, $a->keyId());

    expect($paired->retire($b->keyId()))->toBe($a->keyId());

    $all = $paired->all();

    expect($all)->toHaveCount(1)
        ->and($all[0]->keyId)->toBe($b->keyId())
        ->and($all[0]->replaces)->toBeNull()
        ->and($paired->retire($b->keyId()))->toBeNull();
});

it('trusts no paired key when the setting is not valid JSON, and names no value in the log', function (): void {
    app(SettingsStore::class)->set(PairedConsoles::SettingKey, 'not-json-SECRETISH');
    Log::spy();

    expect(app(PairedConsoles::class)->all())->toBe([]);

    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'agent.paired_consoles'));
    Log::shouldNotHaveReceived('warning', [Mockery::on(static fn (mixed $m): bool => str_contains((string) $m, 'SECRETISH'))]);
    Log::shouldNotHaveReceived('info', [Mockery::on(static fn (mixed $m): bool => str_contains((string) $m, 'SECRETISH'))]);
    Log::shouldNotHaveReceived('error', [Mockery::on(static fn (mixed $m): bool => str_contains((string) $m, 'SECRETISH'))]);
});

it('skips an invalid entry and keeps the valid ones', function () use ($storeConsoles): void {
    $valid = KeyPair::generate();
    $other = KeyPair::generate();

    $storeConsoles([
        ['public_key' => '!!'],
        ['public_key' => $valid->publicKeyBase64(), 'label' => 'ok', 'operator' => null, 'paired_at' => now()->toIso8601String(), 'replaces' => null],
        ['public_key' => $other->publicKeyBase64(), 'replaces' => 'xyz'],
    ]);

    $all = app(PairedConsoles::class)->all();

    expect($all)->toHaveCount(1)
        ->and($all[0]->keyId)->toBe($valid->keyId());
});

it('keeps the setting encrypted at rest', function (): void {
    $key = KeyPair::generate();
    app(PairedConsoles::class)->add($key->publicKey, 'label', null);

    $raw = (string) DB::table('ops_settings')->where('key', PairedConsoles::SettingKey)->value('value');

    expect($raw)->not->toBe('')
        ->and($raw)->not->toContain($key->publicKeyBase64())
        ->and($raw)->not->toContain('consoles');
});

it('forgets the setting when the last key is removed', function (): void {
    $key = KeyPair::generate();
    $paired = app(PairedConsoles::class);

    $paired->add($key->publicKey, null, null);
    $paired->remove($key->keyId());

    expect(app(SettingsStore::class)->get(PairedConsoles::SettingKey))->toBeNull();
});

it('issues a 10-character code from the unambiguous alphabet, shown as two groups of five', function (): void {
    $codes = app(PairingCodes::class);
    $issued = $codes->issue();

    expect($issued->code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/')
        ->and($issued->expiresAt->getTimestamp())->toBe(now()->getTimestamp() + 600);

    $seen = [];

    for ($i = 0; $i < 20; $i++) {
        $seen[] = $codes->issue()->code;
    }

    expect(array_unique($seen))->toHaveCount(20);
});

it('stores only a hash of the code', function (): void {
    $issued = app(PairingCodes::class)->issue();
    $normalized = str_replace('-', '', $issued->code);
    $stored = (string) app(SettingsStore::class)->get(PairingCodes::SettingKey);

    expect($stored)->not->toContain($issued->code)
        ->and($stored)->not->toContain($normalized)
        ->and($stored)->toContain(hash('sha256', $normalized));
});

it('accepts a code once', function (): void {
    $codes = app(PairingCodes::class);
    $issued = $codes->issue();

    expect($codes->consume($issued->code))->toBe(PairingCodeCheck::Accepted)
        ->and($codes->consume($issued->code))->toBe(PairingCodeCheck::Missing);
});

it('accepts the code typed in lower case, without the dash or with spaces', function (): void {
    $codes = app(PairingCodes::class);

    $issued = $codes->issue();
    expect($codes->consume(strtolower($issued->code)))->toBe(PairingCodeCheck::Accepted);

    $issued = $codes->issue();
    expect($codes->consume(str_replace('-', '', $issued->code)))->toBe(PairingCodeCheck::Accepted);

    $issued = $codes->issue();
    expect($codes->consume(str_replace('-', ' ', $issued->code)))->toBe(PairingCodeCheck::Accepted);
});

it('accepts at 599 seconds and refuses an expired code at 600', function (): void {
    $codes = app(PairingCodes::class);

    $issued = $codes->issue();
    $this->travel(599)->seconds();
    expect($codes->consume($issued->code))->toBe(PairingCodeCheck::Accepted);

    $issued = $codes->issue();
    $this->travel(600)->seconds();
    expect($codes->consume($issued->code))->toBe(PairingCodeCheck::Expired)
        ->and(app(SettingsStore::class)->get(PairingCodes::SettingKey))->toBeNull();
});

it('burns the code after five wrong tries', function (): void {
    $codes = app(PairingCodes::class);

    $issued = $codes->issue();
    $wrong = $issued->code === '00000-00000' ? '11111-11111' : '00000-00000';

    for ($i = 0; $i < 4; $i++) {
        expect($codes->consume($wrong))->toBe(PairingCodeCheck::Wrong);
    }

    expect($codes->consume($issued->code))->toBe(PairingCodeCheck::Accepted);

    $issued = $codes->issue();
    $wrong = $issued->code === '00000-00000' ? '11111-11111' : '00000-00000';

    for ($i = 0; $i < 5; $i++) {
        expect($codes->consume($wrong))->toBe(PairingCodeCheck::Wrong);
    }

    expect($codes->consume($issued->code))->toBe(PairingCodeCheck::Missing);
});

it('counts a malformed code as a wrong try', function () use ($codeRecord): void {
    $codes = app(PairingCodes::class);
    $codes->issue();

    expect($codes->consume('***'))->toBe(PairingCodeCheck::Wrong)
        ->and($codeRecord()['failures'])->toBe(1);
});

it('refuses a code whose single use was already claimed', function () use ($codeRecord): void {
    $codes = app(PairingCodes::class);
    $issued = $codes->issue();

    Cache::store(config('ops.agent.cache_store'))->add(PairingCodes::MarkerPrefix.$codeRecord()['hash'], true, 600);

    expect($codes->consume($issued->code))->toBe(PairingCodeCheck::Used)
        ->and(app(SettingsStore::class)->get(PairingCodes::SettingKey))->toBeNull();
});

it('replaces the pending code when a new one is issued', function (): void {
    $codes = app(PairingCodes::class);
    $old = $codes->issue();

    do {
        $new = $codes->issue();
    } while ($new->code === $old->code);

    expect($codes->consume($old->code))->toBe(PairingCodeCheck::Wrong)
        ->and($codes->consume($new->code))->toBe(PairingCodeCheck::Accepted);
});

it('merges config and paired keys, with paired keys granted every scope', function (): void {
    $c = KeyPair::generate();
    $p = KeyPair::generate();
    config()->set('ops.agent.consoles', [['public_key' => $c->publicKeyBase64(), 'scopes' => ['read']]]);
    app(PairedConsoles::class)->add($p->publicKey, 'P', null);

    $trusted = TrustedConsoles::from(config(), app(PairedConsoles::class));
    $config = $trusted->find($c->keyId());
    $paired = $trusted->find($p->keyId());

    expect($trusted->misconfigured)->toBeFalse()
        ->and($trusted->count())->toBe(2)
        ->and($trusted->has($p->keyId()))->toBeTrue()
        ->and($config?->granted)->toBe([Scope::Read])
        ->and($config?->paired)->toBeFalse()
        ->and($paired?->granted)->toBe(Scope::cases())
        ->and($paired?->paired)->toBeTrue();
});

it('lets a config entry win over a paired entry with the same key', function (): void {
    $key = KeyPair::generate();
    config()->set('ops.agent.consoles', [['public_key' => $key->publicKeyBase64(), 'scopes' => ['read']]]);
    app(PairedConsoles::class)->add($key->publicKey, 'same', null);

    $trusted = TrustedConsoles::from(config(), app(PairedConsoles::class));

    expect($trusted->find($key->keyId())?->granted)->toBe([Scope::Read])
        ->and($trusted->find($key->keyId())?->paired)->toBeFalse()
        ->and($trusted->count())->toBe(1);
});

it('treats more than two keys across config and pairing as misconfigured', function (): void {
    $keys = [KeyPair::generate(), KeyPair::generate(), KeyPair::generate()];
    config()->set('ops.agent.consoles', [
        ['public_key' => $keys[0]->publicKeyBase64(), 'scopes' => ['read']],
        ['public_key' => $keys[1]->publicKeyBase64(), 'scopes' => ['read']],
    ]);
    app(PairedConsoles::class)->add($keys[2]->publicKey, null, null);
    Log::spy();

    $trusted = TrustedConsoles::from(config(), app(PairedConsoles::class));

    expect($trusted->misconfigured)->toBeTrue()
        ->and($trusted->all())->toBe([]);

    foreach ($keys as $key) {
        expect($trusted->find($key->keyId()))->toBeNull();
    }

    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'ops.agent.consoles'));
});

it('keeps fromConfig to config keys only', function (): void {
    $c = KeyPair::generate();
    $p = KeyPair::generate();
    config()->set('ops.agent.consoles', [['public_key' => $c->publicKeyBase64(), 'scopes' => ['read']]]);
    app(PairedConsoles::class)->add($p->publicKey, null, null);

    $trusted = TrustedConsoles::fromConfig(config());

    expect($trusted->find($c->keyId()))->not->toBeNull()
        ->and($trusted->find($p->keyId()))->toBeNull();
});
