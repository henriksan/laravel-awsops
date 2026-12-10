<?php

declare(strict_types=1);

namespace LaravelAwsOps\Alarms;

use Carbon\CarbonImmutable;

/**
 * One CloudWatch alarm (DescribeAlarms): metric alarms carry their metric
 * and threshold, composite alarms their rule instead.
 */
final readonly class Alarm
{
    public function __construct(
        public string $name,
        public AlarmState $state,
        public ?string $reason,
        public ?string $description,
        public ?string $namespace,
        public ?string $metric,
        public ?string $statistic,
        public ?string $comparison,
        public ?float $threshold,
        public ?CarbonImmutable $updatedAt,
        public bool $composite = false,
        public ?string $rule = null,
    ) {}

    public function isAlarming(): bool
    {
        return $this->state === AlarmState::Alarm;
    }

    /**
     * "AWS/ElastiCache DatabaseMemoryUsagePercentage Average > 80", or the
     * composite rule.
     */
    public function condition(): string
    {
        if ($this->composite) {
            return (string) $this->rule;
        }

        $operator = match ($this->comparison) {
            'GreaterThanThreshold' => '>',
            'GreaterThanOrEqualToThreshold' => '≥',
            'LessThanThreshold' => '<',
            'LessThanOrEqualToThreshold' => '≤',
            default => $this->comparison,
        };

        $threshold = $this->threshold === null ? null : rtrim(rtrim(number_format($this->threshold, 4, '.', ''), '0'), '.');

        return trim(implode(' ', array_filter([$this->namespace, $this->metric, $this->statistic, $operator, $threshold], fn (?string $part): bool => $part !== null && $part !== '')));
    }
}
