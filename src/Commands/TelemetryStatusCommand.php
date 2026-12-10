<?php

declare(strict_types=1);

namespace LaravelAwsOps\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\TelemetryState;
use LaravelAwsOps\Telemetry\TelemetryWiring;
use Throwable;

/**
 * Whether telemetry is on and why, the queue and its backlog, what was
 * written, dropped and failed. Every external read is guarded, and only
 * class names, SQLSTATEs and counts are printed: never an exception's
 * message, a host, a password or a token.
 */
final class TelemetryStatusCommand extends Command
{
    protected $signature = 'ops:telemetry:status';

    protected $description = 'Show whether telemetry is on and why, pending, dropped and failed batches, and the last write';

    public function handle(Repository $settings, QueueFactory $queues): int
    {
        $state = $this->state();
        $config = TelemetryConfig::fromConfig($settings);
        $counters = $this->counters();
        $count = static fn (TelemetryCounter $counter): string => (string) ($counters[$counter->value] ?? '?');

        $this->line(sprintf('Telemetry: %s — %s', $state->connected ? 'on' : 'off', $state->reason));
        $this->line('Mode: '.$config->mode->value);
        $this->line(sprintf('Queue: %s / %s (driver %s)', $config->connection ?? 'none', $config->queue, $this->driver($settings, $config)));
        $this->line('Pending batches: '.$this->pending($queues, $config));
        $this->line(sprintf(
            'Written: %s batches, %s records; last write %s',
            $count(TelemetryCounter::WrittenBatches),
            $count(TelemetryCounter::WrittenRecords),
            $this->lastWrite(),
        ));
        $this->line(sprintf(
            'Dropped: backpressure %s, over the record cap %s records, sampled out %s, telemetry job\'s own executions %s',
            $count(TelemetryCounter::DroppedBackpressure),
            $count(TelemetryCounter::DroppedRecords),
            $count(TelemetryCounter::SampledOut),
            $count(TelemetryCounter::SelfExcluded),
        ));
        $this->line(sprintf(
            'Errors: ingest %s, failed %s, ambiguous %s, duplicates skipped %s',
            $count(TelemetryCounter::IngestErrors),
            $count(TelemetryCounter::Failed),
            $count(TelemetryCounter::Ambiguous),
            $count(TelemetryCounter::DuplicatesSkipped),
        ));
        $this->line('Last error: '.$this->lastError());
        $this->claimsStore($settings, $config);

        return $state->connected ? self::SUCCESS : self::FAILURE;
    }

    private function state(): TelemetryState
    {
        if (! $this->laravel->bound(TelemetryState::class)) {
            TelemetryWiring::wire($this->laravel);
        }

        /** @var TelemetryState */
        return $this->laravel->make(TelemetryState::class);
    }

    /**
     * @return array<string, int|null>
     */
    private function counters(): array
    {
        try {
            return $this->counterStore()?->all() ?? [];
        } catch (Throwable) {
            return [];
        }
    }

    private function counterStore(): ?TelemetryCounters
    {
        try {
            /** @var TelemetryCounters */
            return $this->laravel->make(TelemetryCounters::class);
        } catch (Throwable) {
            return null;
        }
    }

    private function driver(Repository $settings, TelemetryConfig $config): string
    {
        $driver = $config->connection === null ? null : $settings->get("queue.connections.{$config->connection}.driver");

        return is_string($driver) && $driver !== '' ? $driver : 'unknown';
    }

    private function pending(QueueFactory $queues, TelemetryConfig $config): string
    {
        if ($config->connection === null) {
            return 'unavailable (no queue connection)';
        }

        try {
            $size = $queues->connection($config->connection)->size($config->queue);

            return sprintf('%d (limit %d)', $size, $config->maxPending);
        } catch (Throwable $e) {
            return 'unavailable ('.$e::class.')';
        }
    }

    private function lastWrite(): string
    {
        $at = $this->counterStore()?->lastWrite();

        return $at === null ? 'never' : self::when($at);
    }

    private function lastError(): string
    {
        $error = $this->counterStore()?->lastError();

        if ($error === null) {
            return 'none';
        }

        $sqlstate = $error['sqlstate'] === null ? '' : " ({$error['sqlstate']})";

        return $error['class'].$sqlstate.' at '.self::when($error['at']);
    }

    private function claimsStore(Repository $settings, TelemetryConfig $config): void
    {
        $name = $config->cacheStore ?? $settings->get('cache.default');
        $name = is_string($name) && $name !== '' ? $name : 'unknown';
        $driver = $this->counterStore()?->storeDriver();

        $this->line(sprintf('Claims store: %s (%s)', $name, $driver ?? 'unknown'));

        if ($driver === 'array') {
            $this->warn('Warning: the counters and claims store is an array store: claims do not survive the process: redelivered batches may be written twice. Use a shared store that does not evict, such as redis or database (ops.telemetry.cache_store).');
        }
    }

    private static function when(int $timestamp): string
    {
        $at = Carbon::createFromTimestamp($timestamp, 'UTC');

        return $at->format('Y-m-d H:i:s').' UTC ('.$at->diffForHumans().')';
    }
}
