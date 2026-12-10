<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use LaravelAwsOps\Contracts\TelemetryWriter;

/**
 * Writes through the inner writer, then SIGKILLs its own process: a real
 * worker death right after COMMIT. Only for a forked child.
 */
final class KillsAfterCommitWriter implements TelemetryWriter
{
    public function __construct(private readonly TelemetryWriter $inner) {}

    public function write(array $records): void
    {
        $this->inner->write($records);

        posix_kill(posix_getpid(), SIGKILL);
    }
}
