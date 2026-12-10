<?php

declare(strict_types=1);

namespace LaravelAwsOps\Contracts;

use LaravelAwsOps\Exceptions\TelemetryWriteFailed;

/**
 * Writes one telemetry batch to its store. Called by the queued telemetry
 * job only: one instance per worker process; never called during a host
 * request.
 */
interface TelemetryWriter
{
    /**
     * @param  list<array<string, mixed>>  $records  decoded Nightwatch records, each with `t`
     *
     * @throws TelemetryWriteFailed when the batch was not written: retryable is
     *                              true only when the writer can show nothing committed
     */
    public function write(array $records): void;
}
