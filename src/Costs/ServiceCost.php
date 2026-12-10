<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * One row of the costs table: a service (or "Other", or the totals) with its
 * month to date, its linear estimate of the month and, when last month was
 * read, last month's actual.
 */
final readonly class ServiceCost
{
    public function __construct(
        public string $service,
        public BigDecimal $monthToDate,
        public BigDecimal $estimatedMonth,
        public ?BigDecimal $lastMonth,
    ) {}

    /** Estimated month minus last month; null without last month. */
    public function change(): ?BigDecimal
    {
        return $this->lastMonth === null ? null : $this->estimatedMonth->minus($this->lastMonth);
    }

    /** The change in percent of last month, one decimal; null without a last month above zero. */
    public function changePercent(): ?BigDecimal
    {
        $change = $this->change();

        if ($change === null || $this->lastMonth === null || ! $this->lastMonth->isPositive()) {
            return null;
        }

        return $change->multipliedBy(100)->dividedBy($this->lastMonth, 1, RoundingMode::HalfUp);
    }
}
