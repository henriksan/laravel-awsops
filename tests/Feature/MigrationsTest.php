<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\OpsServiceProvider;

it('creates no ops table with both roles off', function (): void {
    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('ops_settings'))->toBeFalse()
        ->and($this->loadedMigrationPaths())->not->toContain($this->packagePath('database/migrations'));
});

it('publishes the migration while off', function (): void {
    $sources = array_map(
        static fn (string $path): string => (string) (realpath($path) ?: $path),
        array_keys(ServiceProvider::pathsToPublish(OpsServiceProvider::class, 'ops-migrations')),
    );

    expect($sources)->toContain($this->packagePath('database/migrations'));
});

it('loads the migration with the agent on', function (): void {
    $this->rebootWith(agent: true);

    expect($this->loadedMigrationPaths())->toContain($this->packagePath('database/migrations'))
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('ops_settings'))->toBeTrue();
});

it('loads the migration with the console on', function (): void {
    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true);

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('ops_settings'))->toBeTrue();
});

it('is additive and idempotent', function (): void {
    $migration = require $this->migrationPath();

    $migration->up();
    app(SettingsStore::class)->set('github.token', 'ghp_example_value');
    $migration->up();

    expect(app(SettingsStore::class)->get('github.token'))->toBe('ghp_example_value');
});

it('keeps the package table and its secrets on rollback', function (): void {
    $this->rebootWith(agent: true);
    expect(Artisan::call('migrate'))->toBe(0);
    app(SettingsStore::class)->set('github.token', 'ghp_example_value');

    expect(Artisan::call('migrate:rollback'))->toBe(0)
        ->and(Schema::hasTable('ops_settings'))->toBeTrue()
        ->and(app(SettingsStore::class)->get('github.token'))->toBe('ghp_example_value')
        ->and(DB::table('migrations')->where('migration', '2026_12_02_000000_create_ops_settings_table')->exists())->toBeFalse();

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(app(SettingsStore::class)->get('github.token'))->toBe('ghp_example_value');
});

it('leaves a pre-existing host table untouched on migrate and rollback', function (): void {
    $this->rebootWith(agent: true);
    Schema::create('ops_settings', static function ($table): void {
        $table->id();
        $table->string('key')->unique();
        $table->text('value');
        $table->string('host_note')->nullable();
        $table->timestamps();
    });
    DB::table('ops_settings')->insert(['key' => 'host.owned', 'value' => 'host-data', 'host_note' => 'keep me']);
    $columns = Schema::getColumnListing('ops_settings');

    $assertUntouched = function () use ($columns): void {
        $rows = DB::table('ops_settings')->get();

        expect(Schema::hasTable('ops_settings'))->toBeTrue()
            ->and(Schema::getColumnListing('ops_settings'))->toBe($columns)->toContain('host_note')
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]->value)->toBe('host-data')
            ->and($rows[0]->host_note)->toBe('keep me');
    };

    expect(Artisan::call('migrate'))->toBe(0);
    $assertUntouched();

    expect(Artisan::call('migrate:rollback'))->toBe(0);
    $assertUntouched();
});

it('does nothing destructive when down() is called directly', function (): void {
    $migration = require $this->migrationPath();
    $migration->up();
    app(SettingsStore::class)->set('github.token', 'ghp_example_value');

    $migration->down();

    expect(Schema::hasTable('ops_settings'))->toBeTrue()
        ->and(app(SettingsStore::class)->get('github.token'))->toBe('ghp_example_value');

    config(['ops.tables.settings' => 'custom_ops_settings']);
    Schema::create('custom_ops_settings', static function ($table): void {
        $table->id();
        $table->string('key')->unique();
        $table->text('value');
    });
    DB::table('custom_ops_settings')->insert(['key' => 'host.owned', 'value' => 'host-data']);

    $migration->down();

    expect(Schema::hasTable('custom_ops_settings'))->toBeTrue()
        ->and(DB::table('custom_ops_settings')->where('key', 'host.owned')->value('value'))->toBe('host-data');
});
