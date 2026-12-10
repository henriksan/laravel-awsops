<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use LaravelAwsOps\Contracts\TelemetryWriter;
use Throwable;

/**
 * A TelemetryWriter that records each batch it writes. then() scripts the
 * outcome of each call in turn: null succeeds, a Throwable is thrown; past
 * the script every call succeeds.
 */
final class RecordingTelemetryWriter implements TelemetryWriter
{
    /** @var list<list<array<string, mixed>>> */
    public array $batches = [];

    public int $calls = 0;

    /** @var list<Throwable|null> */
    private array $outcomes = [];

    public function then(?Throwable ...$outcomes): self
    {
        $this->outcomes = array_values($outcomes);

        return $this;
    }

    public function write(array $records): void
    {
        $this->calls++;
        $outcome = array_shift($this->outcomes);

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        $this->batches[] = $records;
    }
}
