<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * One Cost Explorer query's outcome and when it was read from AWS (earlier
 * than now when it came from the cache).
 */
final readonly class CostRead
{
    public function __construct(
        public ReadOutcome $outcome,
        public CarbonImmutable $readAt,
    ) {}
}
