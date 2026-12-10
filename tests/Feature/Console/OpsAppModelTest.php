<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\OpsApp;

beforeEach(function (): void {
    $this->pretendConsoleDependencies();

    /** @param array<string, mixed> $overrides */
    $this->attributes = static fn (array $overrides = []): array => array_merge([
        'key' => 'portal',
        'name' => 'Portal',
        'base_url' => 'https://portal.example.test',
        'environment' => 'production',
        'agent_public_key' => str_repeat('A', 43),
        'agent_key_id' => str_repeat('a', 64),
        'scopes' => ['read'],
        'status' => AppStatus::Trusted,
    ], $overrides);
});

it('reads and writes the registry with casts', function (): void {
    $this->rebootWith(console: true);
    expect(Artisan::call('migrate'))->toBe(0);

    $app = OpsApp::query()->create(($this->attributes)([
        'scopes' => ['read', 'act:cache'],
        'aws_services' => ['web'],
        'status' => AppStatus::Trusted,
        'last_seen_at' => now(),
    ]))->fresh();

    expect($app->scopes)->toBe(['read', 'act:cache'])
        ->and($app->aws_services)->toBe(['web'])
        ->and($app->aws_log_groups)->toBeNull()
        ->and($app->status)->toBe(AppStatus::Trusted)
        ->and($app->last_seen_at)->toBeInstanceOf(Carbon::class)
        ->and($app->isTrusted())->toBeTrue();
});

it('lists only known scopes as granted', function (): void {
    $app = new OpsApp(['scopes' => ['read', 'bogus', 'act:cache']]);

    expect($app->grantedScopes())->toBe([Scope::Read, Scope::ActCache]);
});

it('uses the configured table name', function (): void {
    $this->rebootWith(console: true, config: ['ops.tables.apps' => 'fleet_apps']);
    expect(Artisan::call('migrate'))->toBe(0);

    OpsApp::query()->create(($this->attributes)());

    expect((new OpsApp)->getTable())->toBe('fleet_apps')
        ->and(DB::table('fleet_apps')->count())->toBe(1)
        ->and(Schema::hasTable('ops_apps'))->toBeFalse();
});

it('keeps the app key and the agent key unique', function (): void {
    $this->rebootWith(console: true);
    expect(Artisan::call('migrate'))->toBe(0);
    OpsApp::query()->create(($this->attributes)());

    expect(fn () => OpsApp::query()->create(($this->attributes)(['agent_key_id' => str_repeat('b', 64)])))
        ->toThrow(QueryException::class)
        ->and(fn () => OpsApp::query()->create(($this->attributes)(['key' => 'billing'])))
        ->toThrow(QueryException::class)
        ->and(OpsApp::query()->count())->toBe(1);
});

it('knows the self key', function (): void {
    expect(OpsApp::SelfKey)->toBe('self')
        ->and((new OpsApp(['key' => 'self']))->isSelf())->toBeTrue()
        ->and((new OpsApp(['key' => 'portal']))->isSelf())->toBeFalse();
});

it('labels and colours every status', function (AppStatus $status): void {
    expect($status->label())->not->toBe('')
        ->and($status->color())->not->toBe('');
})->with(AppStatus::cases());

it('colours an untrusted app as danger', function (): void {
    expect(AppStatus::Untrusted->color())->toBe('danger')
        ->and(AppStatus::Untrusted->label())->toBe('Untrusted');
});
