<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use LaravelAwsOps\Contracts\TelemetryWriter;

/**
 * Writes through the inner writer, then stops the worker: an in-process
 * stand-in for a crash right after COMMIT.
 */
final class StopsAfterCommitWriter implements TelemetryWriter
{
    public function __construct(private readonly TelemetryWriter $inner) {}

    public function write(array $records): void
    {
        $this->inner->write($records);

        throw new WorkerStopped('worker stopped right after COMMIT');
    }
}
