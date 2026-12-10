<?php

declare(strict_types=1);

namespace LaravelAwsOps\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A telemetry batch was not written. The message names the exception class,
 * the SQLSTATE and the table only: never the writer's own message, which can
 * echo row values, and never a previous exception, since failed jobs store
 * the exception text.
 */
final class TelemetryWriteFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly ?string $sqlstate = null,
        public readonly ?string $table = null,
    ) {
        parent::__construct($message);
    }

    public static function fromWriter(Throwable $e, bool $retryable, ?string $sqlstate, ?string $table): self
    {
        $message = 'Telemetry batch was not written: '.$e::class
            .($sqlstate !== null ? " (SQLSTATE {$sqlstate})" : '')
            .($table !== null ? " on {$table}" : '');

        return new self($message, $retryable, $sqlstate, $table);
    }

    public static function corrupt(): self
    {
        return new self('Telemetry batch could not be decoded', false);
    }

    /**
     * The writer could not prove its commit fence live, so it writes nothing:
     * no row has been sent, so the batch may be retried.
     */
    public static function fenceUnavailable(): self
    {
        return new self('Telemetry batch was not written: the commit fence is unavailable', true);
    }
}
