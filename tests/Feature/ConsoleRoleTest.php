<?php

declare(strict_types=1);

use LaravelAwsOps\Exceptions\MissingDependency;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\CountingProbe;

it('refuses to boot with neither dependency detected', function (): void {
    $this->pretendConsoleDependencies(filament: false, awsSdk: false);

    $e = $this->bootFailure(fn () => $this->rebootWith(console: true));

    expect($e->getMessage())
        ->toContain('filament/filament')
        ->toContain('aws/aws-sdk-php')
        ->toContain('composer require filament/filament:^5 aws/aws-sdk-php:^3');
});

it('boots on real detection with Filament and the SDK installed for development', function (): void {
    $this->rebootWith(console: true);

    expect($this->app->isBooted())->toBeTrue()
        ->and(Requirements::missingForConsole())->toBe([]);
});

it('refuses with Filament absent and the SDK detected', function (): void {
    $this->pretendConsoleDependencies(filament: false, awsSdk: true);

    $e = $this->bootFailure(fn () => $this->rebootWith(console: true));

    expect($e->getMessage())
        ->toContain('filament/filament')
        ->toContain('composer require filament/filament:^5"')
        ->not->toContain('aws/aws-sdk-php');
});

it('refuses with Filament detected and the SDK absent', function (): void {
    $this->pretendConsoleDependencies(filament: true, awsSdk: false);

    $e = $this->bootFailure(fn () => $this->rebootWith(console: true));

    expect($e->getMessage())
        ->toContain('aws/aws-sdk-php')
        ->toContain('composer require aws/aws-sdk-php:^3"')
        ->not->toContain('filament/filament');
});

it('boots with both dependencies detected', function (): void {
    $this->pretendConsoleDependencies();

    $this->rebootWith(console: true);

    expect($this->app->isBooted())->toBeTrue()
        ->and(app('router')->hasMiddlewareGroup('ops-agent'))->toBeFalse();
});

it('checks both dependencies on every console boot', function (): void {
    $filament = new CountingProbe(true);
    $awsSdk = new CountingProbe(true);
    Requirements::detectFilamentUsing(Closure::fromCallable($filament));
    Requirements::detectAwsSdkUsing(Closure::fromCallable($awsSdk));

    $this->rebootWith(console: true);

    expect($filament->calls)->toBe(1)
        ->and($awsSdk->calls)->toBe(1);
});

it('gives one clear sentence', function (): void {
    $this->pretendConsoleDependencies(filament: false);

    $message = $this->bootFailure(fn () => $this->rebootWith(console: true))->getMessage();

    expect($message)
        ->not->toContain("\n")
        ->toEndWith('.')
        ->not->toContain('. ')
        ->toContain('OPS_CONSOLE_ENABLED')
        ->toContain('turn the console off');
});

it('refuses before agent routes with both roles on', function (): void {
    $this->pretendConsoleDependencies(filament: true, awsSdk: false);

    expect(fn () => $this->rebootWith(agent: true, console: true))
        ->toThrow(MissingDependency::class);
});

it('resets the probes to real detection', function (): void {
    $this->pretendConsoleDependencies(filament: true, awsSdk: false);
    Requirements::detectFilamentUsing(null);
    Requirements::detectAwsSdkUsing(null);

    expect(Requirements::filamentInstalled())->toBeTrue()
        ->and(Requirements::awsSdkInstalled())->toBeTrue();
});

it('builds exactly the missing list', function (): void {
    expect(MissingDependency::forConsole(['aws/aws-sdk-php' => '^3'])->getMessage())
        ->toBe('The ops console is on (OPS_CONSOLE_ENABLED) but needs aws/aws-sdk-php ^3: run "composer require aws/aws-sdk-php:^3", or turn the console off.');
});

it('bootFailure refuses a boot that did not fail', function (): void {
    expect(fn () => $this->bootFailure(static fn () => null))
        ->toThrow(RuntimeException::class, 'Expected MissingDependency');
});
