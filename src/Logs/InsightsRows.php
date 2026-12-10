<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

/**
 * The rows of a Logs Insights stats query (LogsInsights::statsRows).
 */
final readonly class InsightsRows
{
    /**
     * @param  list<array<string, string>>  $rows  field => value, in the query's order
     */
    public function __construct(
        public array $rows,
        public string $status,
        public float $recordsScanned = 0,
    ) {}

    public function isComplete(): bool
    {
        return $this->status === 'Complete';
    }
}
