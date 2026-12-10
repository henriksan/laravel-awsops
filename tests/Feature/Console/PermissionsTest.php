<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;

uses(InteractsWithConsole::class);

it('uses the module\'s names by default', function (): void {
    expect(ConsolePermission::View->ability())->toBe('infra_ops.view')
        ->and(ConsolePermission::Operate->ability())->toBe('infra_ops.operate')
        ->and(ConsolePermission::Artisan->ability())->toBe('infra_ops.artisan')
        ->and(ConsolePermission::Secrets->ability())->toBe('infra_ops.secrets')
        ->and(ConsolePermission::Costs->ability())->toBe('infra_ops.costs')
        ->and(ConsolePermission::Fleet->ability())->toBe('infra_ops.fleet')
        ->and(config('ops.console.permissions'))->toBe(ConsolePermission::Defaults);
});

it('follows a renamed ability', function (): void {
    $this->bootConsole(['ops.console.permissions.view' => 'ops.read']);

    $renamed = $this->operator(['ops.read'], totp: false, email: 'renamed@example.test');
    $legacy = $this->operator(['infra_ops.view'], totp: false, email: 'legacy@example.test');

    expect(ConsolePermission::View->ability())->toBe('ops.read')
        ->and(ConsolePermission::View->grantedTo($renamed))->toBeTrue()
        ->and(ConsolePermission::View->grantedTo($legacy))->toBeFalse();
});

it('fails closed on an empty or non-string configured name', function (mixed $name): void {
    $this->bootConsole(['ops.console.permissions.view' => $name]);

    $everything = $this->operator(['', 'x', 'infra_ops.view', 'infra_ops.operate', 'infra_ops.artisan', 'infra_ops.secrets', 'infra_ops.costs'], totp: false);

    expect(ConsolePermission::View->ability())->toBeNull()
        ->and(ConsolePermission::View->grantedTo($everything))->toBeFalse()
        // control: the other permissions still pass
        ->and(ConsolePermission::Operate->grantedTo($everything))->toBeTrue();
})->with([
    'empty string' => [''],
    'array' => [['x']],
]);

it('falls back to the default when the key is missing', function (): void {
    $permissions = config('ops.console.permissions');
    unset($permissions['costs']);
    config()->set('ops.console.permissions', $permissions);

    expect(config()->has('ops.console.permissions.costs'))->toBeFalse()
        ->and(ConsolePermission::Costs->ability())->toBe('infra_ops.costs');

    $permissions = config('ops.console.permissions');
    unset($permissions['fleet']);
    config()->set('ops.console.permissions', $permissions);

    expect(config()->has('ops.console.permissions.fleet'))->toBeFalse()
        ->and(ConsolePermission::Fleet->ability())->toBe('infra_ops.fleet');
});

it('asks only Operators::can', function (): void {
    config()->set('ops.console.permissions.artisan', 'ops.run-artisan');

    $operators = new class implements Operators
    {
        /** @var list<array{0: string, 1: ?Authenticatable}> */
        public array $calls = [];

        public function current(): ?Authenticatable
        {
            return null;
        }

        public function can(string $ability, ?Authenticatable $operator = null): bool
        {
            $this->calls[] = [$ability, $operator];

            return true;
        }

        public function hasTotp(?Authenticatable $operator = null): bool
        {
            return false;
        }

        public function verifyTotp(#[SensitiveParameter] string $code, ?Authenticatable $operator = null): bool
        {
            return false;
        }

        public function displayName(?Authenticatable $operator = null): ?string
        {
            return null;
        }
    };
    $this->app->instance(Operators::class, $operators);

    $gate = Mockery::mock(Gate::class);
    $gate->shouldNotReceive('allows', 'denies', 'check', 'any', 'forUser', 'authorize', 'inspect');
    $this->app->instance(Gate::class, $gate);

    expect(ConsolePermission::Artisan->grantedTo())->toBeTrue()
        ->and($operators->calls)->toBe([['ops.run-artisan', null]]);
});
