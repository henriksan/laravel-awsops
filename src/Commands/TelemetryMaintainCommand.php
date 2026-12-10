<?php

declare(strict_types=1);

namespace LaravelAwsOps\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Exceptions\MissingDependency;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Telemetry\NightOwlMaintenance;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use LaravelAwsOps\Telemetry\TelemetryState;
use LaravelAwsOps\Telemetry\TelemetryWiring;
use Throwable;

/**
 * The NightOwl agent's cleanup tick, run by the scheduler every minute on
 * one server. Partition upkeep is gated hourly through the cache, and the
 * gate advances only when it succeeds (as DrainWorker does). Prints one
 * word per step: never exception text, a host or a password.
 */
final class TelemetryMaintainCommand extends Command
{
    public const string PartitionGateKey = 'ops:telemetry:partitions_at';

    public const int PartitionInterval = 3600;

    protected $signature = 'ops:telemetry:maintain
        {--partitions : Run partition maintenance now}';

    protected $description = 'Run the NightOwl maintenance the agent process used to run (partitions, concurrency rollup, worker saturation)';

    public function handle(CacheFactory $cache, Repository $settings): int
    {
        $missing = Requirements::missingForTelemetry();

        if ($missing !== []) {
            $this->error('Telemetry maintenance did not run: '.MissingDependency::forTelemetry($missing)->getMessage());

            return self::FAILURE;
        }

        $state = $this->state();

        if (! $state->connected) {
            $this->error('Telemetry maintenance did not run: '.$state->reason);

            return self::FAILURE;
        }

        $config = TelemetryConfig::fromConfig($settings);
        $due = $this->option('partitions') || $this->partitionsDue($cache, $config);

        /** @var NightOwlMaintenance $maintenance */
        $maintenance = $this->laravel->make(NightOwlMaintenance::class);
        $results = $maintenance->run($due);

        if (($results['partitions'] ?? null) === true) {
            try {
                $cache->store($config->cacheStore)->forever(self::PartitionGateKey, Carbon::now()->getTimestamp());
            } catch (Throwable) {
                // the next run tries partitions again
            }
        }

        foreach (NightOwlMaintenance::Steps as $step) {
            $result = array_key_exists($step, $results) ? $results[$step] : false;
            $this->line(sprintf('%s: %s', $step, match ($result) {
                true => 'done',
                false => 'failed',
                null => 'not due',
            }));
        }

        return in_array(false, $results, true) ? self::FAILURE : self::SUCCESS;
    }

    private function partitionsDue(CacheFactory $cache, TelemetryConfig $config): bool
    {
        try {
            $checked = $cache->store($config->cacheStore)->get(self::PartitionGateKey);
        } catch (Throwable) {
            return true;
        }

        return ! is_numeric($checked)
            || Carbon::now()->getTimestamp() - (int) $checked > self::PartitionInterval;
    }

    private function state(): TelemetryState
    {
        if (! $this->laravel->bound(TelemetryState::class)) {
            TelemetryWiring::wire($this->laravel);
        }

        /** @var TelemetryState */
        return $this->laravel->make(TelemetryState::class);
    }
}
