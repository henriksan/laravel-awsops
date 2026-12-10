<?php

declare(strict_types=1);

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodeCheck;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;

beforeEach(function (): void {
    $this->rebootWith(agent: true);
    $this->migrateSettingsTable();
});

/** @return array{0: int, 1: string} exit code and output */
$run = static function (string $command, array $parameters = []): array {
    $code = Artisan::call($command, $parameters);

    return [$code, Artisan::output()];
};

/** The code printed on the "Pairing code:" line. */
$printedCode = static function (string $output): string {
    expect($output)->toMatch('/Pairing code: [0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}\b/');
    preg_match('/Pairing code: ([0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5})/', $output, $m);

    return $m[1];
};

/** @return list<array{public_key: string}> */
$configKeys = static fn (KeyPair ...$keys): array => array_map(
    static fn (KeyPair $key): array => ['public_key' => $key->publicKeyBase64(), 'scopes' => ['read']],
    $keys,
);

$unpairedAudits = static fn () => AuditEntry::query()->where('action', AuditAction::AgentUnpaired->value);

it('prints a one-time code, its lifetime and this app\'s fingerprint', function () use ($run, $printedCode): void {
    [$code, $output] = $run('ops:pair');
    $pairing = $printedCode($output);

    expect($code)->toBe(0)
        ->and($output)->toContain('Valid for 10 minutes, once')
        ->toContain('This app\'s fingerprint (key id): '.app(AppKeys::class)->current()->keyId())
        ->and(app(PairingCodes::class)->consume($pairing))->toBe(PairingCodeCheck::Accepted);
});

it('creates the key pair when the app has none', function () use ($run): void {
    expect(app(AppKeys::class)->exists())->toBeFalse();

    [$code, $output] = $run('ops:pair');

    expect($code)->toBe(0)
        ->and($output)->toContain('Created this app\'s signing key pair.')
        ->and(app(AppKeys::class)->exists())->toBeTrue();
});

it('never stores the code itself', function () use ($run, $printedCode): void {
    [, $output] = $run('ops:pair');
    $pairing = $printedCode($output);
    $bare = str_replace('-', '', $pairing);

    $decrypted = (string) app(SettingsStore::class)->get(PairingCodes::SettingKey);
    $raw = (string) DB::table('ops_settings')->where('key', PairingCodes::SettingKey)->value('value');

    expect($decrypted)->not->toBe('')
        ->not->toContain($pairing)
        ->not->toContain($bare)
        ->and($raw)->not->toBe('')
        ->not->toContain($pairing)
        ->not->toContain($bare);
});

it('replaces the previous code', function () use ($run, $printedCode): void {
    [, $first] = $run('ops:pair');
    [, $second] = $run('ops:pair');
    $codes = app(PairingCodes::class);

    expect($codes->consume($printedCode($first)))->toBe(PairingCodeCheck::Wrong)
        ->and($codes->consume($printedCode($second)))->toBe(PairingCodeCheck::Accepted);
});

it('warns when the cap grants nothing', function () use ($run): void {
    config(['ops.agent.scopes' => []]);
    [, $empty] = $run('ops:pair');

    config(['ops.agent.scopes' => ['read']]);
    [, $read] = $run('ops:pair');

    expect($empty)->toContain('ops.agent.scopes is empty')
        ->and($read)->not->toContain('ops.agent.scopes is empty');
});

it('warns when two console keys are already trusted', function () use ($run, $configKeys): void {
    config(['ops.agent.consoles' => $configKeys(KeyPair::generate(), KeyPair::generate())]);

    [$code, $output] = $run('ops:pair');

    expect($code)->toBe(0)
        ->and($output)->toContain('already trusts two console keys');
});

it('lists config and paired console keys without issuing a code', function () use ($run, $configKeys): void {
    $config = KeyPair::generate();
    $pairedKey = KeyPair::generate();
    config(['ops.agent.consoles' => $configKeys($config)]);
    app(PairedConsoles::class)->add($pairedKey->publicKey, 'Platform', null);

    [$code, $output] = $run('ops:pair', ['--list' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain($config->keyId().'  config (ops.agent.consoles)')
        ->toContain($pairedKey->keyId().'  paired  Platform')
        ->not->toContain('Pairing code')
        ->and(app(SettingsStore::class)->get(PairingCodes::SettingKey))->toBeNull();
});

it('refuses with the agent role off', function () use ($run): void {
    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true);
    $this->migrateSettingsTable();

    [$code, $output] = $run('ops:pair');

    expect($code)->toBe(1)
        ->and($output)->toContain('The agent role is off')
        ->and(app(SettingsStore::class)->get(PairingCodes::SettingKey))->toBeNull();

    [$code, $output] = $run('ops:unpair', ['key_id' => str_repeat('a', 64), '--force' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('The agent role is off');
});

it('is absent with both roles off', function (): void {
    expect(Artisan::all())->toHaveKey('ops:pair')
        ->toHaveKey('ops:unpair');

    // Artisan's starting callbacks are static; a fresh process has none.
    ConsoleApplication::forgetBootstrappers();
    $this->rebootWith();
    // The first app's migration rollback runs at teardown, on this app.
    $this->migrateSettingsTable();

    expect(Artisan::all())->not->toHaveKey('ops:pair')
        ->not->toHaveKey('ops:unpair');
});

it('unpairs a paired key after confirmation and audits it', function () use ($unpairedAudits): void {
    $key = KeyPair::generate();
    app(PairedConsoles::class)->add($key->publicKey, 'Platform', null);
    $id = $key->keyId();

    $this->artisan('ops:unpair', ['key_id' => $id])
        ->expectsConfirmation("Stop trusting console key {$id}? That console can no longer call this app.", 'yes')
        ->assertExitCode(0);

    $audit = $unpairedAudits()->sole();

    expect(app(PairedConsoles::class)->find($id))->toBeNull()
        ->and($audit->target)->toBe($id)
        ->and($audit->details['via'])->toBe('cli')
        ->and($audit->details['removed'])->toBe([$id])
        ->and($audit->status)->toBe('succeeded');
});

it('does not unpair when the operator says no', function () use ($unpairedAudits): void {
    $key = KeyPair::generate();
    app(PairedConsoles::class)->add($key->publicKey, null, null);
    $id = $key->keyId();

    $this->artisan('ops:unpair', ['key_id' => $id])
        ->expectsConfirmation("Stop trusting console key {$id}? That console can no longer call this app.", 'no')
        ->expectsOutput('Not unpaired.')
        ->assertExitCode(1);

    expect(app(PairedConsoles::class)->find($id))->not->toBeNull()
        ->and($unpairedAudits()->count())->toBe(0);
});

it('unpairs without asking with --force', function () use ($run): void {
    $key = KeyPair::generate();
    app(PairedConsoles::class)->add($key->publicKey, null, null);

    [$code, $output] = $run('ops:unpair', ['key_id' => strtoupper($key->keyId()), '--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Unpaired: '.$key->keyId())
        ->and(app(PairedConsoles::class)->find($key->keyId()))->toBeNull();
});

it('removes the successor of an unpaired key too', function () use ($run): void {
    $first = KeyPair::generate();
    $successor = KeyPair::generate();
    $paired = app(PairedConsoles::class);
    $paired->add($first->publicKey, null, null);
    $paired->add($successor->publicKey, null, null, $first->keyId());

    [$code, $output] = $run('ops:unpair', ['key_id' => $first->keyId(), '--force' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain($first->keyId())
        ->toContain($successor->keyId())
        ->and($paired->all())->toBe([]);
});

it('refuses to unpair a config key, an unknown key or a malformed id', function () use ($run, $configKeys, $unpairedAudits): void {
    $config = KeyPair::generate();
    $pairedKey = KeyPair::generate();
    config(['ops.agent.consoles' => $configKeys($config)]);
    app(PairedConsoles::class)->add($pairedKey->publicKey, 'Platform', null);
    $before = app(SettingsStore::class)->get(PairedConsoles::SettingKey);

    $cases = [
        $config->keyId() => 'That key is set in ops.agent.consoles; remove it from the config instead.',
        KeyPair::generate()->keyId() => 'No paired console has that key id.',
        'xyz' => 'That is not a key id (64 hexadecimal characters).',
        str_repeat('g', 64) => 'That is not a key id (64 hexadecimal characters).',
    ];

    foreach ($cases as $id => $message) {
        [$code, $output] = $run('ops:unpair', ['key_id' => (string) $id, '--force' => true]);

        expect($code)->toBe(1)
            ->and($output)->toContain($message);
    }

    expect(app(SettingsStore::class)->get(PairedConsoles::SettingKey))->toBe($before)
        ->and(app(PairedConsoles::class)->find($pairedKey->keyId()))->not->toBeNull()
        ->and($unpairedAudits()->count())->toBe(0);
});

it('fails clearly on a corrupt stored key', function () use ($run): void {
    app(SettingsStore::class)->set(AppKeys::SettingKey, 'bm90LWEta2V5');

    [$code, $output] = $run('ops:pair');

    expect($code)->toBe(1)
        ->and($output)->toContain('signing.ed25519_secret_key')
        ->not->toContain('bm90LWEta2V5');
});
