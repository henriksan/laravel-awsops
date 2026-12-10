<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

/**
 * Whether telemetry is attached to Nightwatch in this process, and why.
 */
final readonly class TelemetryState
{
    public function __construct(
        public bool $connected,
        public string $reason,
        public ?TelemetryMode $mode = null,
    ) {}
}
