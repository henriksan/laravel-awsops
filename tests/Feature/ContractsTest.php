<?php

declare(strict_types=1);

use LaravelAwsOps\Contracts\Integrations;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Contracts\PasskeyVerifier;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Integrations\NullIntegrations;
use LaravelAwsOps\Operators\GuardOperators;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Security\Passkeys;
use LaravelAwsOps\Settings\DatabaseSettingsStore;
use LaravelAwsOps\Telemetry\NightOwlWriter;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\FakePasskeyVerifier;

it('adds the operator and table config', function (): void {
    expect(config('ops.operators.guard'))->toBeNull()
        ->and(config('ops.operators.model'))->toBeNull()
        ->and(config('ops.tables.settings'))->toBe('ops_settings')
        ->and((string) json_encode(config('ops')))->not->toContain('App\\\\');
});

it('resolves the defaults with both roles off', function (): void {
    expect(app(Operators::class))->toBeInstanceOf(GuardOperators::class)
        ->and(app(SettingsStore::class))->toBeInstanceOf(DatabaseSettingsStore::class)
        ->and(app(Integrations::class))->toBeInstanceOf(NullIntegrations::class)
        ->and(app(TelemetryWriter::class))->toBeInstanceOf(NightOwlWriter::class);
});

it('leaves PasskeyVerifier unbound', function (): void {
    expect(app()->bound(PasskeyVerifier::class))->toBeFalse();
});

it('keeps a host binding made before the provider registers', function (string $contract, string $how): void {
    $double = $this->createStub($contract);

    if ($how === 'instance') {
        app()->instance($contract, $double);
    } else {
        app()->bind($contract, static fn (): object => $double);
    }

    (new OpsServiceProvider(app()))->register();

    expect(app($contract))->toBe($double);
})->with([Operators::class, SettingsStore::class, Integrations::class, TelemetryWriter::class])->with(['instance', 'bind']);

it('scopes Operators to the request', function (): void {
    $a = app(Operators::class);

    app()->forgetScopedInstances();

    expect(app(Operators::class))->not->toBe($a);
});

it('keeps NullIntegrations inert', function (): void {
    $integrations = app(Integrations::class);
    $routes = count(app('router')->getRoutes());

    $integrations->registerConsoleLink('https://ops.example.test/ops');

    expect($integrations->helpUrl('overview'))->toBeNull()
        ->and(count(app('router')->getRoutes()))->toBe($routes);
});

it('does not offer passkeys without a binding', function (): void {
    $passkeys = app(Passkeys::class);

    expect($passkeys->verifier())->toBeNull()
        ->and($passkeys->offeredTo(new User(['id' => 1, 'email' => 'ops@example.test'])))->toBeFalse();
});

it('offers passkeys when bound and registered', function (): void {
    app()->instance(PasskeyVerifier::class, new FakePasskeyVerifier(true));
    $passkeys = app(Passkeys::class);

    expect($passkeys->verifier())->toBeInstanceOf(PasskeyVerifier::class)
        ->and($passkeys->offeredTo(new User(['id' => 1, 'email' => 'ops@example.test'])))->toBeTrue();
});

it('does not offer passkeys when the operator has none', function (): void {
    app()->instance(PasskeyVerifier::class, new FakePasskeyVerifier(false));

    expect(app(Passkeys::class)->offeredTo(new User(['id' => 1, 'email' => 'ops@example.test'])))->toBeFalse();
});

it('does not offer passkeys to a guest', function (): void {
    app()->instance(PasskeyVerifier::class, new FakePasskeyVerifier(true));

    expect(app(Passkeys::class)->offeredTo(null))->toBeFalse();
});

it('ignores a passkey binding of the wrong type', function (): void {
    app()->bind(PasskeyVerifier::class, static fn (): stdClass => new stdClass);

    expect(app(Passkeys::class)->verifier())->toBeNull();
});
