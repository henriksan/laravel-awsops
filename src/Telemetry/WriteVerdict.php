<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

/**
 * What a failed NightOwl write left behind, read from the fork's public state
 * and the commit fence.
 */
enum WriteVerdict
{
    /** COMMIT returned in this call; only a step after it failed. */
    case Committed;

    /** Nothing committed: the claim may be released and the batch retried. */
    case RolledBack;

    /** COMMIT was sent and may or may not have landed: never retried. */
    case Ambiguous;
}
