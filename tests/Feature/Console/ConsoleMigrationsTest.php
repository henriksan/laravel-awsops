<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates the console tables with the console on and none with both roles off', function (): void {
    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('ops_audit'))->toBeFalse()
        ->and(Schema::hasTable('ops_artisan_runs'))->toBeFalse()
        ->and(Schema::hasTable('ops_apps'))->toBeFalse();

    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true);

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('ops_audit'))->toBeTrue()
        ->and(Schema::hasTable('ops_artisan_runs'))->toBeTrue()
        ->and(Schema::hasTable('ops_apps'))->toBeTrue();
});

it('honours configured names', function (): void {
    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true, config: [
        'ops.tables.audit' => 'infra_ops_audit',
        'ops.tables.artisan_runs' => 'infra_ops_artisan_runs',
        'ops.tables.apps' => 'fleet_apps',
    ]);

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('infra_ops_audit'))->toBeTrue()
        ->and(Schema::hasTable('infra_ops_artisan_runs'))->toBeTrue()
        ->and(Schema::hasTable('fleet_apps'))->toBeTrue()
        ->and(Schema::hasTable('ops_audit'))->toBeFalse()
        ->and(Schema::hasTable('ops_artisan_runs'))->toBeFalse()
        ->and(Schema::hasTable('ops_apps'))->toBeFalse();
});

it('leaves a pre-existing host table untouched', function (): void {
    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true, config: ['ops.tables.audit' => 'infra_ops_audit']);
    Schema::create('infra_ops_audit', static function ($table): void {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('action', 64);
        $table->string('host_note')->nullable();
    });
    DB::table('infra_ops_audit')->insert(['user_id' => 7, 'action' => 'view.logs', 'host_note' => 'keep me']);
    $columns = Schema::getColumnListing('infra_ops_audit');

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::getColumnListing('infra_ops_audit'))->toBe($columns)->toContain('host_note')
        ->and(DB::table('infra_ops_audit')->count())->toBe(1)
        ->and(DB::table('infra_ops_audit')->value('host_note'))->toBe('keep me');
});

it('keeps every table and its rows on migrate:rollback and when down() is called directly', function (): void {
    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true);
    expect(Artisan::call('migrate'))->toBe(0);
    DB::table('ops_audit')->insert(['action' => 'view.logs', 'status' => 'ok', 'ip' => '', 'user_agent' => '']);
    DB::table('ops_artisan_runs')->insert(['command_line' => 'about', 'status' => 'succeeded']);
    DB::table('ops_apps')->insert([
        'key' => 'portal', 'name' => 'Portal', 'base_url' => 'https://portal.example.test',
        'environment' => 'production', 'agent_public_key' => str_repeat('A', 43),
        'agent_key_id' => str_repeat('b', 64), 'scopes' => '["read"]', 'status' => 'trusted',
    ]);

    $assertKept = function (): void {
        expect(Schema::hasTable('ops_audit'))->toBeTrue()
            ->and(Schema::hasTable('ops_artisan_runs'))->toBeTrue()
            ->and(Schema::hasTable('ops_apps'))->toBeTrue()
            ->and(DB::table('ops_audit')->count())->toBe(1)
            ->and(DB::table('ops_artisan_runs')->count())->toBe(1)
            ->and(DB::table('ops_apps')->count())->toBe(1);
    };

    expect(Artisan::call('migrate:rollback'))->toBe(0);
    $assertKept();

    foreach (['2026_12_03_000000_create_ops_audit_table.php', '2026_12_03_000100_create_ops_artisan_runs_table.php', '2026_12_03_000200_create_ops_apps_table.php'] as $file) {
        (require $this->packagePath('database/migrations/'.$file))->down();
    }
    $assertKept();
});

it('has the module\'s columns', function (): void {
    $this->pretendConsoleDependencies();
    $this->rebootWith(console: true);
    expect(Artisan::call('migrate'))->toBe(0);

    expect(Schema::getColumnListing('ops_audit'))->toBe([
        'id', 'user_id', 'user_email', 'action', 'target', 'reason', 'details', 'status',
        'step_up_method', 'ip', 'user_agent', 'created_at', 'finished_at',
    ])->and(Schema::getColumnListing('ops_artisan_runs'))->toBe([
        'id', 'user_id', 'user_email', 'command_line', 'status', 'exit_code', 'output',
        'cancel_requested', 'started_at', 'finished_at', 'created_at', 'updated_at',
    ])->and(Schema::getColumnListing('ops_apps'))->toBe([
        'id', 'key', 'name', 'base_url', 'environment', 'agent_public_key', 'agent_key_id', 'scopes',
        'aws_cluster', 'aws_services', 'aws_log_groups', 'aws_queues', 'aws_role_arn',
        'status', 'untrusted_reason', 'last_seen_at', 'created_by', 'updated_by',
        'created_at', 'updated_at',
    ]);
});
