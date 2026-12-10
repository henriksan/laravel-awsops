<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Filament\Pages\RunningItems;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator();
});

it('shows the current app\'s queue depths per connection and prefix, and audits view.running_items', function (): void {
    $redis = $this->fakeRedis([
        'llen rho_database_queues:default' => 12,
        'zcard rho_database_queues:default:delayed' => 3,
        'zcard rho_database_queues:default:reserved' => 1,
        'llen platform_database_queues:default' => 1500,
        'llen shop_database_queues:default' => 98765,
    ]);

    $this->get('/ops/self/running-items')
        ->assertOk()
        ->assertSee(['Queues', 'Waiting', 'Delayed', 'Running (reserved)'])
        ->assertSeeInOrder(['RHO', 'default', '12', '3', '1', 'Platform', 'default', '1,500'])
        ->assertDontSee('98,765');

    $keys = collect($redis->sent)->map(fn (array $sent): string => (string) ($sent[1][0] ?? ''));

    expect(AuditEntry::query()->where('action', AuditAction::ViewRunningItems->value)->count())->toBe(1)
        ->and($keys->filter(fn (string $key): bool => str_starts_with($key, 'shop_'))->all())->toBe([])
        ->and($keys->unique()->values()->all())->toBe([
            'rho_database_queues:default',
            'rho_database_queues:default:delayed',
            'rho_database_queues:default:reserved',
            'platform_database_queues:default',
            'platform_database_queues:default:delayed',
            'platform_database_queues:default:reserved',
        ]);

    Filament::setCurrentPanel('ops');
    Livewire::test(RunningItems::class)->call('$refresh');

    expect(AuditEntry::query()->where('action', AuditAction::ViewRunningItems->value)->count())->toBe(2);
});

it('shows a Redis failure as unavailable instead of failing', function (): void {
    $this->fakeRedis(null);

    $this->get('/ops/self/running-items')
        ->assertOk()
        ->assertSee(['Unavailable', 'Redis is not reachable']);
});
