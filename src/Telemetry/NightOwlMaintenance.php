<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Closure;
use NightOwl\Agent\RecordWriter;
use Throwable;

/**
 * The cleanup tick the NightOwl agent's DrainWorker ran (v2.4.8), as one
 * scheduled run: partition leftovers, the concurrency rollup, partition
 * upkeep when due, and the worker saturation check. Each step is guarded:
 * a throw is reported as false, never surfaced.
 */
final class NightOwlMaintenance
{
    public const array Steps = ['heal', 'concurrency', 'partitions', 'saturation'];

    /** @var Closure(): RecordWriter */
    private readonly Closure $factory;

    /**
     * @param  (Closure(): RecordWriter)|null  $factory  a fresh writer per run
     */
    public function __construct(?Closure $factory = null)
    {
        $this->factory = $factory ?? static fn (): RecordWriter => RecordWriter::fromConfig();
    }

    /**
     * @return array<string, bool|null> step => true (done), false (failed), null (not due)
     */
    public function run(bool $partitions): array
    {
        try {
            $writer = ($this->factory)();
        } catch (Throwable) {
            return [
                'heal' => false,
                'concurrency' => false,
                'partitions' => $partitions ? false : null,
                'saturation' => false,
            ];
        }

        return [
            'heal' => self::guard(static function () use ($writer): bool {
                $writer->healRawPartitionLeftovers();

                return true;
            }),
            'concurrency' => self::guard(static function () use ($writer): bool {
                $writer->maintainConcurrencyRollup(time());

                return true;
            }),
            'partitions' => $partitions
                ? self::guard(static fn (): bool => $writer->maintainRawPartitions())
                : null,
            'saturation' => self::guard(static function () use ($writer): bool {
                $writer->checkWorkerSaturation();

                return true;
            }),
        ];
    }

    /**
     * @param  Closure(): bool  $step
     */
    private static function guard(Closure $step): bool
    {
        try {
            return $step();
        } catch (Throwable) {
            return false;
        }
    }
}
