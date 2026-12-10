<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use LaravelAwsOps\Exceptions\MissingDependency;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use LaravelAwsOps\Telemetry\TelemetryMode;

it('ships telemetry off with safe defaults', function (): void {
    $telemetry = TelemetryConfig::fromConfig(config());

    expect($telemetry->enabled)->toBeFalse()
        ->and($telemetry->mode)->toBe(TelemetryMode::Instead)
        ->and($telemetry->queue)->toBe('ops-telemetry')
        ->and($telemetry->maxPending)->toBe(10000)
        ->and($telemetry->maxBatchRecords)->toBe(10000)
        ->and($telemetry->sampling)->toBe([
            'requests' => 1.0, 'commands' => 1.0, 'jobs' => 1.0, 'scheduled_tasks' => 1.0, 'exceptions' => 1.0,
        ])
        ->and($telemetry->claimTtl)->toBe(86400)
        ->and($telemetry->pruneAt)->toBe('03:30')
        ->and($telemetry->maintenanceEnabled)->toBeTrue()
        ->and($telemetry->cacheStore)->toBeNull()
        ->and(config('ops.telemetry.connection'))->toBeNull()
        ->and($telemetry->problem())->toBeNull();
});

it('reads the switch from the environment', function (): void {
    $fresh = fn (): TelemetryConfig => TelemetryConfig::fromConfig(new Repository(['ops' => $this->freshOpsConfig()]));

    foreach (['true' => true, '1' => true, 'false' => false, 'garbage' => false] as $value => $expected) {
        $this->setOpsEnv('OPS_TELEMETRY_ENABLED', (string) $value);
        expect($fresh()->enabled)->toBe($expected, "OPS_TELEMETRY_ENABLED={$value}");
    }

    $this->setOpsEnv('OPS_TELEMETRY_QUEUE', '');
    expect($fresh()->queue)->toBe('ops-telemetry');

    $this->setOpsEnv('OPS_TELEMETRY_MODE', 'alongside');
    expect($fresh()->mode)->toBe(TelemetryMode::Alongside);

    $this->setOpsEnv('OPS_TELEMETRY_CONNECTION', 'telemetry-redis');
    expect($fresh()->connection)->toBe('telemetry-redis');

    $this->setOpsEnv('OPS_TELEMETRY_QUEUE', 'ops-batches');
    expect($fresh()->queue)->toBe('ops-batches');

    $this->setOpsEnv('OPS_TELEMETRY_CACHE_STORE', 'telemetry-cache');
    expect($fresh()->cacheStore)->toBe('telemetry-cache');
});

it('names an unknown mode instead of guessing one', function (string $mode): void {
    $config = new Repository(['ops' => ['telemetry' => config('ops.telemetry')]]);
    $config->set('ops.telemetry.mode', $mode);

    expect(TelemetryConfig::fromConfig($config)->problem())
        ->toContain("\"{$mode}\"")
        ->toContain('instead')
        ->toContain('alongside');
})->with(['bogus', 'Alongside', 'parallel']);

it("falls back to the app's default queue connection", function (): void {
    config()->set('ops.telemetry.connection', null);
    config()->set('queue.default', 'redis');
    expect(TelemetryConfig::fromConfig(config())->connection)->toBe('redis');

    config()->set('ops.telemetry.connection', 'telemetry');
    expect(TelemetryConfig::fromConfig(config())->connection)->toBe('telemetry');
});

it('normalises bad values', function (): void {
    $with = static function (string $key, mixed $value): TelemetryConfig {
        $config = new Repository(['ops' => ['telemetry' => config('ops.telemetry')]]);
        $config->set("ops.telemetry.{$key}", $value);

        return TelemetryConfig::fromConfig($config);
    };

    expect($with('max_pending', -5)->maxPending)->toBe(10000)
        ->and($with('max_pending', 0)->maxPending)->toBe(10000)
        ->and($with('max_pending', 10 ** 9)->maxPending)->toBe(1_000_000)
        ->and($with('max_pending', '20')->maxPending)->toBe(20)
        ->and($with('max_pending', 'x')->maxPending)->toBe(10000)
        ->and($with('sampling.requests', 2.5)->sampling['requests'])->toBe(1.0)
        ->and($with('sampling.requests', -1)->sampling['requests'])->toBe(0.0)
        ->and($with('sampling.requests', 'abc')->sampling['requests'])->toBe(1.0)
        ->and($with('max_batch_records', 0)->maxBatchRecords)->toBe(10000)
        ->and($with('max_batch_records', 50)->maxBatchRecords)->toBe(10000)
        ->and($with('max_batch_records', 10 ** 9)->maxBatchRecords)->toBe(1_000_000)
        ->and($with('claim_ttl', 0)->claimTtl)->toBe(86400)
        ->and($with('claim_ttl', 5)->claimTtl)->toBe(86400)
        ->and($with('claim_ttl', 10 ** 9)->claimTtl)->toBe(604_800)
        ->and($with('maintenance.prune_at', '25:00')->pruneAt)->toBe('03:30');
});

it('refuses drivers that would write in-process or drop', function (string $driver): void {
    config()->set('ops.telemetry.connection', 'telemetry');
    config()->set('queue.connections.telemetry', ['driver' => $driver]);

    expect(TelemetryConfig::fromConfig(config())->queueProblem(config()))->toContain($driver);
})->with(['sync', 'deferred', 'background', 'null']);

it('accepts real queue drivers and names a missing connection', function (): void {
    config()->set('ops.telemetry.connection', 'telemetry');

    foreach (['redis', 'database'] as $driver) {
        config()->set('queue.connections.telemetry', ['driver' => $driver]);
        expect(TelemetryConfig::fromConfig(config())->queueProblem(config()))->toBeNull();
    }

    config()->set('ops.telemetry.connection', 'nowhere');
    expect(TelemetryConfig::fromConfig(config())->queueProblem(config()))->toContain('nowhere');
});

it('detects the packages without loading them', function (): void {
    expect(Requirements::nightwatchInstalled())->toBeTrue()
        ->and(Requirements::nightOwlInstalled())->toBeTrue()
        ->and(Requirements::missingForTelemetry())->toBe([]);

    Requirements::detectNightwatchUsing(static fn (): bool => false);
    Requirements::detectNightOwlUsing(static fn (): bool => false);

    expect(Requirements::missingForTelemetry())->toBe([
        'laravel/nightwatch' => '^1.26',
        'nightowl/agent' => '2.4.8',
    ]);
});

it('explains a missing package clearly', function (): void {
    $message = MissingDependency::forTelemetry(['laravel/nightwatch' => '^1.26', 'nightowl/agent' => '2.4.8'])->getMessage();

    expect($message)->toContain('OPS_TELEMETRY_ENABLED')
        ->toContain('composer require laravel/nightwatch:^1.26 nightowl/agent:2.4.8')
        ->toContain('https://github.com/henriksan/nightowl-agent')
        ->toContain('turn telemetry off');
});
