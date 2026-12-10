<?php

declare(strict_types=1);

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Signing\AppKeys;

beforeEach(function (): void {
    $this->rebootWith(agent: true);
    $this->migrateSettingsTable();
});

/** @return array{0: int, 1: string} exit code and output */
$runKeys = static function (array $parameters = []): array {
    $code = Artisan::call('ops:keys', $parameters);

    return [$code, Artisan::output()];
};

$storedSecret = static fn (): string => (string) app(SettingsStore::class)->get(AppKeys::SettingKey);

/** True when any 16-character window of $secret appears in $output. */
$leaksWindow = static function (string $secret, string $output): bool {
    for ($i = 0; $i + 16 <= strlen($secret); $i++) {
        if (str_contains($output, substr($secret, $i, 16))) {
            return true;
        }
    }

    return false;
};

it('creates and prints', function () use ($runKeys): void {
    [$code, $output] = $runKeys();
    $key = app(AppKeys::class)->current();

    expect($code)->toBe(0)
        ->and($key)->not->toBeNull()
        ->and($output)->toContain('Created this app\'s signing key pair.')
        ->toContain('Public key (Ed25519, base64): '.$key->publicKeyBase64())
        ->toContain('Fingerprint (key id): '.$key->keyId())
        ->and(DB::table('ops_settings')->where('key', 'signing.ed25519_secret_key')->exists())->toBeTrue();
});

it('encrypts at rest', function () use ($runKeys, $storedSecret): void {
    $runKeys();

    $raw = (string) DB::table('ops_settings')->where('key', AppKeys::SettingKey)->value('value');

    expect($raw)->not->toBe('')
        ->not->toContain($storedSecret());
});

it('shows without rotating', function () use ($runKeys): void {
    $runKeys();
    $fingerprint = app(AppKeys::class)->current()->keyId();

    [$code, $output] = $runKeys();

    expect($code)->toBe(0)
        ->and($output)->toContain('Fingerprint (key id): '.$fingerprint)
        ->not->toContain('Created')
        ->and(app(AppKeys::class)->current()->keyId())->toBe($fingerprint);
});

it('never prints the secret', function () use ($runKeys, $storedSecret, $leaksWindow): void {
    [, $created] = $runKeys();
    $first = $storedSecret();
    [, $shown] = $runKeys();
    [, $rotated] = $runKeys(['--rotate' => true, '--force' => true]);
    $second = $storedSecret();

    expect($first)->not->toBe($second)
        ->and($leaksWindow($first, $created.$shown.$rotated))->toBeFalse()
        ->and($leaksWindow($second, $created.$shown.$rotated))->toBeFalse();
});

it('rotates only when asked', function () use ($runKeys): void {
    $runKeys();
    $first = app(AppKeys::class)->current()->keyId();

    [$code] = $runKeys(['--rotate' => true, '--force' => true]);
    $second = app(AppKeys::class)->current()->keyId();

    expect($code)->toBe(0)
        ->and($second)->not->toBe($first);

    [$code, $output] = $runKeys(['--rotate' => true, '--no-interaction' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('Not rotated.')
        ->and(app(AppKeys::class)->current()->keyId())->toBe($second);

    $this->artisan('ops:keys', ['--rotate' => true])
        ->expectsConfirmation('Replace this app\'s signing key? Consoles and agents that pinned the old fingerprint stop trusting this app.', 'no')
        ->expectsOutput('Not rotated.')
        ->assertExitCode(1);

    expect(app(AppKeys::class)->current()->keyId())->toBe($second);
});

it('is absent with both roles off', function (): void {
    expect(Artisan::all())->toHaveKey('ops:keys');

    // Artisan's starting callbacks are static; a fresh process has none.
    ConsoleApplication::forgetBootstrappers();
    $this->rebootWith();
    // The first app's migration rollback runs at teardown, on this app.
    $this->migrateSettingsTable();

    expect(Artisan::all())->not->toHaveKey('ops:keys');
});

it('fails clearly on a corrupt stored key', function (): void {
    app(SettingsStore::class)->set(AppKeys::SettingKey, 'bm90LWEta2V5');

    try {
        app(AppKeys::class)->current();
        $this->fail('A corrupt key was accepted.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('signing.ed25519_secret_key')
            ->not->toContain('bm90LWEta2V5');
    }
});
