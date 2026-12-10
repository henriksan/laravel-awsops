<?php

declare(strict_types=1);

use Filament\FilamentServiceProvider;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\ConsoleProviders;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\LivewireServiceProvider;

uses(InteractsWithConsole::class);

it('boots the console on real detection with Filament and Livewire loaded', function (): void {
    $this->bootConsole();

    expect($this->app->isBooted())->toBeTrue()
        ->and($this->app->providerIsLoaded(FilamentServiceProvider::class))->toBeTrue()
        ->and($this->app->providerIsLoaded(LivewireServiceProvider::class))->toBeTrue()
        ->and(Requirements::missingForConsole())->toBe([]);
});

it('registers no Filament provider with the console off', function (): void {
    $this->rebootWith(agent: true);

    expect($this->app->providerIsLoaded(FilamentServiceProvider::class))->toBeFalse()
        ->and($this->app->providerIsLoaded(LivewireServiceProvider::class))->toBeFalse();
});

it('grants an operator exactly the abilities given', function (): void {
    $this->bootConsole();

    $operator = $this->operator(['infra_ops.view']);
    $stranger = User::query()->create(['name' => 'Bea Stranger', 'email' => 'stranger@example.test']);
    $operators = app(Operators::class);

    expect($operators->can('infra_ops.view', $operator))->toBeTrue()
        ->and($operators->can('infra_ops.operate', $operator))->toBeFalse()
        ->and($operators->can('infra_ops.view', $stranger))->toBeFalse()
        ->and($operators->can('infra_ops.operate', $stranger))->toBeFalse()
        ->and($operators->hasTotp($operator))->toBeTrue()
        ->and($operators->verifyTotp($this->currentTotpCode($operator), $operator))->toBeTrue();
});

it('discovers Filament\'s and Livewire\'s providers but never Fortify\'s', function (): void {
    $providers = ConsoleProviders::discovered();

    expect($providers)->toContain(FilamentServiceProvider::class)
        ->toContain(LivewireServiceProvider::class)
        ->not->toContain('Laravel\\Fortify\\FortifyServiceProvider')
        // dependencies first
        ->and(array_search(LivewireServiceProvider::class, $providers, true))
        ->toBeLessThan(array_search(FilamentServiceProvider::class, $providers, true));
});

it('applies rebootWith config before providers register', function (): void {
    $seen = null;
    Requirements::detectFilamentUsing(static function () use (&$seen): bool {
        // Called from OpsServiceProvider::boot(), while providers start.
        $seen = config('ops.console.path');

        return true;
    });

    $this->rebootWith(console: true, config: ['ops.console.path' => 'admin/ops']);

    expect($seen)->toBe('admin/ops')
        ->and(config('ops.console.path'))->toBe('admin/ops');
});
