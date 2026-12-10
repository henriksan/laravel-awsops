<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Contracts\Config\Repository;

/**
 * ops.telemetry, normalised: every value is in range or its default.
 */
final readonly class TelemetryConfig
{
    public const string DefaultQueue = 'ops-telemetry';

    /** Drivers that would write in the host process or drop silently. */
    public const array RefusedDrivers = ['sync', 'deferred', 'background', 'null'];

    public const array SamplingKeys = ['requests', 'commands', 'jobs', 'scheduled_tasks', 'exceptions'];

    /**
     * @param  array{requests: float, commands: float, jobs: float, scheduled_tasks: float, exceptions: float}  $sampling
     */
    public function __construct(
        public bool $enabled,
        public TelemetryMode $mode,
        public ?string $connection,
        public string $queue,
        public int $maxPending,
        public int $maxBatchRecords,
        public array $sampling,
        public ?string $cacheStore,
        public int $claimTtl,
        public bool $maintenanceEnabled,
        public string $pruneAt,
        public ?string $unknownMode = null,
    ) {}

    public static function fromConfig(Repository $config): self
    {
        $sampling = [];
        foreach (self::SamplingKeys as $key) {
            $sampling[$key] = self::normaliseRate($config->get("ops.telemetry.sampling.{$key}"));
        }

        /** @var array{requests: float, commands: float, jobs: float, scheduled_tasks: float, exceptions: float} $sampling */
        $queue = $config->get('ops.telemetry.queue');
        $cacheStore = $config->get('ops.telemetry.cache_store');
        $pruneAt = $config->get('ops.telemetry.maintenance.prune_at');
        $rawMode = $config->get('ops.telemetry.mode');
        $mode = is_string($rawMode) ? TelemetryMode::tryFrom($rawMode) : null;

        return new self(
            enabled: filter_var($config->get('ops.telemetry.enabled', false), FILTER_VALIDATE_BOOL),
            mode: $mode ?? TelemetryMode::Instead,
            connection: self::connection($config),
            queue: is_string($queue) && $queue !== '' ? $queue : self::DefaultQueue,
            maxPending: self::bounded($config->get('ops.telemetry.max_pending'), 1, 1_000_000, 10_000),
            maxBatchRecords: self::bounded($config->get('ops.telemetry.max_batch_records'), 100, 1_000_000, 10_000),
            sampling: $sampling,
            cacheStore: is_string($cacheStore) && $cacheStore !== '' ? $cacheStore : null,
            claimTtl: self::bounded($config->get('ops.telemetry.claim_ttl'), 60, 604_800, 86_400),
            maintenanceEnabled: filter_var($config->get('ops.telemetry.maintenance.enabled', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
            pruneAt: is_string($pruneAt) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $pruneAt) === 1 ? $pruneAt : '03:30',
            unknownMode: $mode === null && $rawMode !== null ? (is_scalar($rawMode) ? (string) $rawMode : get_debug_type($rawMode)) : null,
        );
    }

    /**
     * Why this configuration cannot be used, or null when it can.
     */
    public function problem(): ?string
    {
        if ($this->unknownMode === null) {
            return null;
        }

        $modes = implode(' or ', array_map(static fn (TelemetryMode $mode): string => $mode->value, TelemetryMode::cases()));

        return "Unknown telemetry mode \"{$this->unknownMode}\" (OPS_TELEMETRY_MODE): use {$modes}; telemetry stays off.";
    }

    /**
     * Why the telemetry queue cannot be used, or null when it can.
     */
    public function queueProblem(Repository $config): ?string
    {
        if ($this->connection === null) {
            return 'No queue connection is configured for telemetry (ops.telemetry.connection or queue.default).';
        }

        $settings = $config->get("queue.connections.{$this->connection}");

        if (! is_array($settings)) {
            return "The telemetry queue connection \"{$this->connection}\" is not defined in queue.connections.";
        }

        $driver = $settings['driver'] ?? null;

        if (! is_string($driver) || $driver === '') {
            return "The telemetry queue connection \"{$this->connection}\" has no driver.";
        }

        if (in_array($driver, self::RefusedDrivers, true)) {
            return "The telemetry queue connection \"{$this->connection}\" uses the {$driver} driver, which would write in the host process or drop batches: use a real queue (redis, database, sqs).";
        }

        return null;
    }

    public function rate(string $key): float
    {
        return $this->sampling[$key] ?? 1.0;
    }

    private static function connection(Repository $config): ?string
    {
        foreach (['ops.telemetry.connection', 'queue.default'] as $key) {
            $value = $config->get($key);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private static function bounded(mixed $value, int $min, int $max, int $default): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $min) {
            return $default;
        }

        return min($max, $value);
    }

    private static function normaliseRate(mixed $value): float
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return 1.0;
        }

        $rate = (float) $value;

        return is_nan($rate) ? 1.0 : max(0.0, min(1.0, $rate));
    }
}
