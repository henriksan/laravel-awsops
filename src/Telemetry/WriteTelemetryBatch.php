<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use Throwable;

/**
 * Writes one queued telemetry batch, at most once.
 *
 * No feedback loop: handle() leaves its own execution unsampled in
 * Nightwatch, so the write is never recorded as telemetry.
 *
 * Guarantee: at most once, never twice. The batch is claimed before the
 * writer runs, so a worker that dies after COMMIT never replays it, and the
 * writer itself fences the NightOwl fork's internal retry after COMMIT. The
 * claim is released only for a failure the writer proves committed nothing
 * (TelemetryWriteFailed::$retryable), which the queue then retries; an
 * ambiguous batch is counted and never retried; anything else propagates
 * with the claim held, so the redelivery counts it as ambiguous and skips.
 */
final class WriteTelemetryBatch implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(
        public readonly string $batchId,
        public readonly string $payload,
        public readonly int $records,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(
        TelemetryWriter $writer,
        BatchClaims $claims,
        TelemetryCounters $counters,
        Container $app,
    ): void {
        NightwatchBridge::dontSample($app);

        $records = BatchCodec::decode($this->payload);

        if ($records === null) {
            $this->fail(TelemetryWriteFailed::corrupt());

            return;
        }

        // A store failure throws out here: the queue retries, never writes unclaimed.
        switch ($claims->claim($this->batchId)) {
            case ClaimResult::Written:
                $counters->bump(TelemetryCounter::DuplicatesSkipped);

                return;
            case ClaimResult::Interrupted:
                $counters->bump(TelemetryCounter::Ambiguous);

                return;
            case ClaimResult::Claimed:
                break;
        }

        try {
            $writer->write($records);
        } catch (TelemetryWriteFailed $e) {
            if ($e->retryable) {
                $claims->release($this->batchId);

                throw $e;
            }

            $claims->markAmbiguous($this->batchId);
            $counters->bump(TelemetryCounter::Ambiguous);
            $counters->recordError($e);

            return;
        }

        $claims->markWritten($this->batchId);
        $counters->recordWrite(count($records));
    }

    public function failed(?Throwable $e): void
    {
        try {
            $counters = app(TelemetryCounters::class);
            $counters->bump(TelemetryCounter::Failed);

            if ($e !== null) {
                $counters->recordError($e);
            }
        } catch (Throwable) {
            // fail-open
        }
    }
}
