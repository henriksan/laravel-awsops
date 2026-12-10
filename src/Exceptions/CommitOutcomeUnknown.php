<?php

declare(strict_types=1);

namespace LaravelAwsOps\Exceptions;

use PDOException;

/**
 * The NightOwl writer began the same batch again after its COMMIT was sent,
 * so whether that COMMIT landed is unknown and a re-run could write every
 * row twice. Thrown by the commit fence to stop the re-run.
 *
 * The SQLSTATE is in class 08 on purpose. RecordWriter::refreshColumnLimits()
 * swallows non-connection errors but rethrows class-08 ones, and write()'s
 * retry catch rethrows whatever its re-run throws, so this always leaves
 * RecordWriter::write() and never re-sends a row. Any other class could be
 * swallowed, letting the next (throttled, same-phase) stamp pass unseen.
 */
final class CommitOutcomeUnknown extends PDOException
{
    public const string SqlState = '08000';

    public static function rerunAfterCommit(): self
    {
        $e = new self('The telemetry writer started the batch again after its COMMIT was sent; stopped so it is not written twice.');
        $e->errorInfo = [self::SqlState, null, null];
        $e->code = self::SqlState;

        return $e;
    }
}
