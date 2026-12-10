<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Closure;
use Illuminate\Container\Container as ContainerInstance;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Support\Carbon;
use Laravel\Nightwatch\Contracts\Ingest;
use LaravelAwsOps\Settings\SettingsOverlay;
use RuntimeException;
use Throwable;

/**
 * Nightwatch's ingest, replaced by the queue: each execution's records are
 * buffered and pushed as exactly one WriteTelemetryBatch at digest(), which
 * Nightwatch calls once at the end of a request, job or command. Nothing is
 * written in the host process and nothing here ever throws into it, except
 * ping(), the diagnostic.
 *
 * No feedback loop: the push runs through the quiet hook (Core::ignore()),
 * records written while pushing are dropped, and a batch about the
 * telemetry job itself is never queued.
 */
final class QueueIngest implements Ingest
{
    /** Records the batch cap never drops: an execution's root and its exceptions. */
    public const array RootTypes = ['request', 'command', 'job-attempt', 'scheduled-task', 'exception'];

    public const int RetryAfterFailureSeconds = 5;

    /** @var list<array<mixed>> */
    private array $records = [];

    private int $overflow = 0;

    private bool $urgent = false;

    private bool $pushing = false;

    private bool $shutdownArmed = false;

    private float $unavailableUntil = 0.0;

    /** @var (Closure(callable): mixed)|null */
    private ?Closure $quietly = null;

    /** Nightwatch's buffer-full signal, stored only: a batch is never split. */
    private bool $digestWhenFull = true;

    /** The Settings page's values this config was built from (SettingsOverlay::generation()). */
    private int $settingsGeneration = 0;

    public function __construct(
        private readonly QueueFactory $queues,
        private TelemetryConfig $config,
        private TelemetrySampler $sampler,
        private readonly TelemetryCounters $counters,
    ) {
        // Built from the current values: only a later change rebuilds.
        $this->settingsGeneration = SettingsOverlay::generation();
    }

    public static function fromContainer(Container $app): self
    {
        /** @var Repository $settings */
        $settings = $app->make('config');
        $config = TelemetryConfig::fromConfig($settings);

        return new self(
            $app->make(QueueFactory::class),
            $config,
            TelemetrySampler::fromConfig($config),
            $app->make(TelemetryCounters::class),
        );
    }

    public function write(array $record): void
    {
        try {
            if ($this->pushing) {
                return;
            }

            if (count($this->records) >= $this->config->maxBatchRecords
                && ! in_array($record['t'] ?? null, self::RootTypes, true)) {
                $this->overflow++;

                return;
            }

            $this->records[] = $record;
        } catch (Throwable) {
            // fail-open
        }
    }

    /**
     * Buffered into the same batch, never sent on its own. A shutdown hook
     * pushes it only when the execution never reaches digest(), e.g. after
     * a fatal error.
     */
    public function writeNow(array $record): void
    {
        try {
            if ($this->pushing) {
                return;
            }

            $this->write($record);
            $this->urgent = true;

            if (! $this->shutdownArmed) {
                $this->shutdownArmed = true;
                register_shutdown_function(fn () => $this->pushLeftovers());
            }
        } catch (Throwable) {
            // fail-open
        }
    }

    /**
     * Not swallowed: nightwatch:status decides reachability by whether this throws.
     */
    public function ping(): void
    {
        $this->connection()->size($this->config->queue);
    }

    /** Stored only: digest() is the one push per execution. */
    public function shouldDigest(bool $bool = true): void
    {
        $this->shouldDigestWhenBufferIsFull($bool);
    }

    /**
     * Stored only: Nightwatch's buffer-full signal never splits a batch here.
     * The memory bound is ops.telemetry.max_batch_records, which drops
     * non-root overflow and keeps the execution one complete batch.
     */
    public function shouldDigestWhenBufferIsFull(bool $bool = true): void
    {
        $this->digestWhenFull = $bool;
    }

    public function digest(): void
    {
        $batch = $this->records;
        $overflow = $this->overflow;
        $this->flush();

        if ($batch === []) {
            return;
        }

        try {
            $this->push($batch, $overflow);
        } catch (Throwable $e) {
            $this->counters->bump(TelemetryCounter::IngestErrors);
            $this->counters->recordError($e);
        }
    }

    /** Discards the buffer, as Nightwatch's own ingest does for an unsampled execution. */
    public function flush(): void
    {
        $this->records = [];
        $this->overflow = 0;
        $this->urgent = false;
    }

    /** The shutdown path: push only an urgent record no digest() has taken. */
    public function pushLeftovers(): void
    {
        if ($this->urgent && $this->records !== []) {
            $this->digest();
        }
    }

    /** Nightwatch's last buffer-full signal; it never splits a batch here. */
    public function digestsWhenBufferIsFull(): bool
    {
        return $this->digestWhenFull;
    }

    /** Buffered records, for the status command and tests. */
    public function pending(): int
    {
        return count($this->records);
    }

    /**
     * @internal Set by TelemetryWiring: runs the push with recording paused.
     *
     * @param  Closure(callable): mixed  $quietly
     */
    public function useQuietly(Closure $quietly): void
    {
        $this->quietly = $quietly;
    }

    /**
     * Sample rates and the backpressure limit changed on the Settings page:
     * rebuilt from the current config, which SettingsOverlay updated. The
     * queue and the on/off switch are wired at boot and stay.
     */
    private function followSettings(): void
    {
        $generation = SettingsOverlay::generation();

        if ($generation === $this->settingsGeneration) {
            return;
        }

        $this->settingsGeneration = $generation;

        try {
            $current = TelemetryConfig::fromConfig(ContainerInstance::getInstance()->make('config'));
            $this->config = new TelemetryConfig(
                enabled: $this->config->enabled,
                mode: $this->config->mode,
                connection: $this->config->connection,
                queue: $this->config->queue,
                maxPending: $current->maxPending,
                maxBatchRecords: $this->config->maxBatchRecords,
                sampling: $current->sampling,
                cacheStore: $this->config->cacheStore,
                claimTtl: $this->config->claimTtl,
                maintenanceEnabled: $this->config->maintenanceEnabled,
                pruneAt: $this->config->pruneAt,
                unknownMode: $this->config->unknownMode,
            );
            $this->sampler = TelemetrySampler::fromConfig($this->config);
        } catch (Throwable) {
            // fail-open: the previous rates stay
        }
    }

    /**
     * @param  list<array<mixed>>  $batch
     */
    private function push(array $batch, int $overflow): void
    {
        foreach ($batch as $record) {
            if (($record['t'] ?? null) === 'job-attempt' && ($record['name'] ?? null) === WriteTelemetryBatch::class) {
                $this->counters->bump(TelemetryCounter::SelfExcluded);

                return;
            }
        }

        $this->followSettings();

        if (! $this->sampler->keep($batch)) {
            $this->counters->bump(TelemetryCounter::SampledOut);

            return;
        }

        if (self::now() < $this->unavailableUntil) {
            $this->counters->bump(TelemetryCounter::IngestErrors);

            return;
        }

        $quietly = $this->quietly ?? static fn (callable $callback): mixed => $callback();

        try {
            $quietly(function () use ($batch, $overflow): void {
                $this->pushing = true;

                try {
                    $connection = $this->connection();

                    if ($connection->size($this->config->queue) > $this->config->maxPending) {
                        $this->counters->bump(TelemetryCounter::DroppedBackpressure);

                        return;
                    }

                    $connection->pushOn($this->config->queue, new WriteTelemetryBatch(
                        bin2hex(random_bytes(16)),
                        BatchCodec::encode($batch),
                        count($batch),
                    ));

                    $this->counters->bump(TelemetryCounter::DroppedRecords, $overflow);
                } finally {
                    $this->pushing = false;
                }
            });
        } catch (Throwable $e) {
            $this->unavailableUntil = self::now() + self::RetryAfterFailureSeconds;

            throw $e;
        }
    }

    private function connection(): Queue
    {
        /** @var Repository $settings */
        $settings = config();

        if (($problem = $this->config->queueProblem($settings)) !== null) {
            throw new RuntimeException($problem);
        }

        return $this->queues->connection($this->config->connection);
    }

    private static function now(): float
    {
        return Carbon::now()->getTimestampMs() / 1000;
    }
}
