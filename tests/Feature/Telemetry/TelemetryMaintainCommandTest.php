<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Commands\TelemetryMaintainCommand;
use LaravelAwsOps\Telemetry\NightOwlMaintenance;
use LaravelAwsOps\Telemetry\TelemetryState;
use LaravelAwsOps\Tests\Support\InteractsWithNightOwlPostgres;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;

/*
 * D10: ops:telemetry:maintain runs the NightOwl agent's cleanup tick, says
 * one word per step and never leaks the database's host or password.
 */

uses(InteractsWithTelemetry::class, InteractsWithNightOwlPostgres::class);

/*
 * bindMaintenance(): NightOwlMaintenance on a stand-in for RecordWriter (final): each step
 * succeeds unless named in $failing, where it throws a message carrying a
 * password and a host. Bound with a connected TelemetryState: the harness
 * does not boot Nightwatch, and maintenance runs in the scheduler process.
 * $failing lists step names: heal, concurrency, partitions or saturation.
 */
beforeEach(function (): void {
    $this->bindMaintenance = static function (array $failing = []): object {
        $writer = new class($failing)
        {
            /** @var list<string> */
            public array $calls = [];

            /** @param list<string> $failing */
            public function __construct(private array $failing) {}

            public function healRawPartitionLeftovers(): void
            {
                $this->step('heal');
            }

            public function maintainConcurrencyRollup(int $now): void
            {
                $this->step('concurrency');
            }

            public function maintainRawPartitions(): bool
            {
                $this->step('partitions');

                return true;
            }

            public function checkWorkerSaturation(): void
            {
                $this->step('saturation');
            }

            private function step(string $name): void
            {
                $this->calls[] = $name;

                if (in_array($name, $this->failing, true)) {
                    throw new RuntimeException('SQLSTATE[08006] connection failed: password=SECRET host=db.internal');
                }
            }
        };

        app()->instance(NightOwlMaintenance::class, new NightOwlMaintenance(static fn () => $writer));
        app()->instance(TelemetryState::class, new TelemetryState(true, 'wired for the maintenance test'));

        return $writer;
    };
});

afterEach(function (): void {
    $this->tearDownNightOwlPostgres();
    $this->flushTelemetry();
});

it('refuses to run while telemetry is off', function (): void {
    $exit = Artisan::call('ops:telemetry:maintain');

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Telemetry is off (OPS_TELEMETRY_ENABLED is not true).');
});

it('runs every due step and prints one word per step', function (): void {
    $writer = ($this->bindMaintenance)();

    $exit = Artisan::call('ops:telemetry:maintain');
    $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));

    expect($exit)->toBe(0)
        ->and($lines)->toBe(['heal: done', 'concurrency: done', 'partitions: done', 'saturation: done'])
        ->and($writer->calls)->toBe(['heal', 'concurrency', 'partitions', 'saturation']);
});

it('runs partitions at most hourly, and only a successful partitions step sets the clock', function (): void {
    $writer = ($this->bindMaintenance)();

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: done')
        ->and(Cache::get(TelemetryMaintainCommand::PartitionGateKey))->not->toBeNull();

    $this->travel(30)->minutes();

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: not due');

    $this->travel(31)->minutes();

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: done')
        ->and(array_count_values($writer->calls)['partitions'])->toBe(2);

    // A failed partitions step leaves the clock alone: the next run is due again.
    Cache::forget(TelemetryMaintainCommand::PartitionGateKey);
    ($this->bindMaintenance)(['partitions']);

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(1)
        ->and(Artisan::output())->toContain('partitions: failed')
        ->and(Cache::get(TelemetryMaintainCommand::PartitionGateKey))->toBeNull();

    ($this->bindMaintenance)();

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: done');
});

it('exits 1 on a failing step, runs the others, and prints no secret', function (): void {
    $writer = ($this->bindMaintenance)(['heal']);

    $exit = Artisan::call('ops:telemetry:maintain');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('heal: failed')
        ->toContain('concurrency: done')
        ->toContain('saturation: done')
        ->not->toContain('SECRET')
        ->not->toContain('db.internal')
        ->not->toContain('SQLSTATE')
        ->and($writer->calls)->toBe(['heal', 'concurrency', 'partitions', 'saturation']);
});

it('marks every due step failed when no writer can be built', function (): void {
    ($this->bindMaintenance)();
    app()->instance(NightOwlMaintenance::class, new NightOwlMaintenance(static fn () => throw new RuntimeException('password=SECRET')));

    $exit = Artisan::call('ops:telemetry:maintain');

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('heal: failed')
        ->toContain('concurrency: failed')
        ->toContain('partitions: failed')
        ->toContain('saturation: failed')
        ->not->toContain('SECRET');
});

it('reports a failing database step without leaking it', function (): void {
    $this->bootTelemetry([
        'nightowl.database.host' => '127.0.0.1',
        'nightowl.database.port' => 1,
        'nightowl.database.database' => 'nightowl',
        'nightowl.database.username' => 'nightowl',
        'nightowl.database.password' => 'pg-secret-123',
        'nightowl.drain_connection.connect_timeout' => 1,
    ]);

    expect(app(TelemetryState::class)->connected)->toBeTrue();

    // NightOwl error_logs its own failures to the server log, as the agent
    // did; the command's output is what an operator sees.
    $this->expectErrorLog();

    $exit = Artisan::call('ops:telemetry:maintain');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('heal: ')
        ->toContain('concurrency: ')
        ->toContain('partitions: failed')
        ->toContain('saturation: ')
        ->not->toContain('pg-secret-123')
        ->not->toContain('127.0.0.1')
        ->and(Cache::get(TelemetryMaintainCommand::PartitionGateKey))->toBeNull();
});

it('runs every step against a migrated NightOwl database and gates partitions hourly', function (): void {
    $this->setUpNightOwlPostgres();
    // The scheduler process runs maintenance; Nightwatch need not record here.
    $this->app->instance(TelemetryState::class, new TelemetryState(true, 'wired for the maintenance test'));

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: done')
        ->toContain('heal: done')
        ->toContain('concurrency: done')
        ->toContain('saturation: done')
        ->and(Cache::store('telemetry_file')->get(TelemetryMaintainCommand::PartitionGateKey))->not->toBeNull();

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: not due');

    expect(Artisan::call('ops:telemetry:maintain', ['--partitions' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: done');

    $this->travel(3601)->seconds();

    expect(Artisan::call('ops:telemetry:maintain'))->toBe(0)
        ->and(Artisan::output())->toContain('partitions: done');
});
