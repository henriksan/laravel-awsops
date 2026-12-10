<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

enum ClaimResult
{
    /** This delivery holds the claim and may write. */
    case Claimed;

    /** The batch was written, or counted as ambiguous: skip it. */
    case Written;

    /** An earlier delivery claimed it and never finished: skip it. */
    case Interrupted;
}
