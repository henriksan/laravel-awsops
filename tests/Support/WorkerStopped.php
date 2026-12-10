<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use RuntimeException;

/**
 * A worker stopping in-process right after COMMIT. Not a
 * TelemetryWriteFailed, so WriteTelemetryBatch lets it propagate with the
 * batch claim held, exactly as a crash would leave it.
 */
final class WorkerStopped extends RuntimeException {}
