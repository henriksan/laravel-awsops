<?php

declare(strict_types=1);

use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Settings\OpsSettings;
use LaravelAwsOps\Settings\SettingsOverlay;

// The Settings page's values over the config: applied at boot and per
// request, job and command; a change reaches a process within
// CheckSeconds through the version stamp; a reset brings back the config
// value; a store that cannot be read leaves the config as it is.

beforeEach(function (): void {
    $this->migrateSettingsTable();
});

it('does nothing without stored values', function (): void {
    config()->set('ops.agent.rate_limit', 300);
    $generation = SettingsOverlay::generation();

    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(300)
        ->and(SettingsOverlay::generation())->toBe($generation);
});

it('lays a stored value over the config and puts the config value back on reset', function (): void {
    config()->set('ops.agent.rate_limit', 300);
    $settings = app(OpsSettings::class);

    $settings->put(['ops.agent.rate_limit' => 42]);
    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(42);

    $settings->put(['ops.agent.rate_limit' => 43]);
    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(43);

    $settings->forget('ops.agent.rate_limit');
    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(300)
        ->and($settings->stored())->toBe([]);
});

it('picks up another process\'s change by its version stamp, not before', function (): void {
    app(OpsSettings::class)->put(['ops.agent.rate_limit' => 42]);
    SettingsOverlay::apply(app());

    // Another process stores a value without this process knowing.
    app(SettingsStore::class)->set(OpsSettings::StoreKey, json_encode(['ops.agent.rate_limit' => 77]));
    SettingsOverlay::expireCheck();
    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(42);

    cache()->forever(SettingsOverlay::VersionKey, 'another');
    SettingsOverlay::expireCheck();
    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(77);
});

it('ignores keys the page does not own', function (): void {
    app(SettingsStore::class)->set(OpsSettings::StoreKey, json_encode(['app.key' => 'nope', 'ops.agent.rate_limit' => 5]));

    expect(app(OpsSettings::class)->stored())->toBe(['ops.agent.rate_limit' => 5]);
});

it('fails open when the store cannot be read', function (): void {
    config()->set('ops.agent.rate_limit', 300);
    app()->instance(SettingsStore::class, new class implements SettingsStore
    {
        public function get(string $key): ?string
        {
            throw new RuntimeException('down');
        }

        public function set(string $key, #[SensitiveParameter] string $value): void {}

        public function forget(string $key): void {}
    });
    app()->forgetInstance(OpsSettings::class);

    SettingsOverlay::apply(app());

    expect(config('ops.agent.rate_limit'))->toBe(300);
});

it('accepts good values and refuses bad ones', function (string $key, string $input, mixed $expected): void {
    $definition = OpsSettings::definition($key);

    if ($expected instanceof Closure) {
        expect(fn () => OpsSettings::parse($definition, $input))->toThrow(InvalidArgumentException::class);
    } else {
        expect(OpsSettings::parse($definition, $input))->toBe($expected);
    }
})->with([
    'repo' => ['ops.infra_mode.github.repo', 'acme/infra', 'acme/infra'],
    'bad repo' => ['ops.infra_mode.github.repo', 'acme', fn () => null],
    'workflow' => ['ops.infra_mode.github.workflow', 'infra.yml', 'infra.yml'],
    'bad workflow' => ['ops.infra_mode.github.workflow', 'infra.sh', fn () => null],
    'ref' => ['ops.infra_mode.github.ref', 'release/1.2', 'release/1.2'],
    'bad ref' => ['ops.infra_mode.github.ref', 'a..b', fn () => null],
    'sample rate' => ['ops.telemetry.sampling.requests', '0.1', 0.1],
    'sample rate above 1' => ['ops.telemetry.sampling.requests', '1.5', fn () => null],
    'bool' => ['ops.telemetry.enabled', 'false', false],
    'max pending' => ['ops.telemetry.max_pending', '500', 500],
    'max pending 0' => ['ops.telemetry.max_pending', '0', fn () => null],
    'environments' => ['ops.apm.environments', 'shop, billing', ['shop', 'billing']],
    'scopes' => ['ops.agent.scopes', 'apm, read', ['read', 'apm']],
    'unknown scope' => ['ops.agent.scopes', 'read, root', fn () => null],
    'ips' => ['ops.agent.allowed_ips', '10.0.0.0/8, 2001:db8::1', ['10.0.0.0/8', '2001:db8::1']],
    'bad cidr' => ['ops.agent.allowed_ips', '10.0.0.0/33', fn () => null],
    'not an ip' => ['ops.agent.allowed_ips', 'example.com', fn () => null],
    'rate limit' => ['ops.agent.rate_limit', '600', 600],
    'artisan' => ['ops.agent.artisan.allowed', 'about, queue:failed', ['about', 'queue:failed']],
    'bad artisan' => ['ops.agent.artisan.allowed', 'rm -rf', fn () => null],
]);

it('offers the app\'s own database connections, and none', function (): void {
    config()->set('database.connections.nightowl_ro', ['driver' => 'pgsql']);
    $definition = OpsSettings::definition('ops.apm.connection');

    expect(OpsSettings::parse($definition, 'nightowl_ro'))->toBe('nightowl_ro')
        ->and(OpsSettings::parse($definition, ''))->toBeNull()
        ->and(fn () => OpsSettings::parse($definition, 'elsewhere'))->toThrow(InvalidArgumentException::class);
});

it('marks only telemetry on/off as needing a restart', function (): void {
    $restart = array_keys(array_filter(OpsSettings::definitions(), fn ($definition) => $definition->restart));

    expect($restart)->toBe(['ops.telemetry.enabled']);
});
