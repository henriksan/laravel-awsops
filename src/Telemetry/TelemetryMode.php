<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

enum TelemetryMode: string
{
    /** The queue replaces Nightwatch's own ingest. */
    case Instead = 'instead';

    /** Nightwatch's own ingest is kept and the queue gets a copy. */
    case Alongside = 'alongside';
}
