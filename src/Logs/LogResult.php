<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

use Carbon\CarbonImmutable;

final readonly class LogResult
{
    /**
     * @param  list<LogLine>  $lines  newest first, redacted
     */
    public function __construct(
        public array $lines,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $status,
        public float $recordsScanned = 0,
    ) {}

    public function isComplete(): bool
    {
        return $this->status === 'Complete';
    }
}
