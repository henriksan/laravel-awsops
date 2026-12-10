<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Carbon\CarbonImmutable;

/**
 * What the console's costs view shows: each query's read and, when the month to date
 * was read, the computed report. Only the month to date is always read.
 */
final readonly class CostSnapshot
{
    public function __construct(
        public CarbonImmutable $today,
        public CostRead $monthToDate,
        public ?CostRead $forecast,
        public ?CostRead $lastMonth,
        public ?CostRead $daily,
        public ?CostReport $report,
    ) {}

    /** When the oldest of the shown reads came from Cost Explorer. */
    public function dataAsOf(): CarbonImmutable
    {
        $reads = array_filter([$this->monthToDate, $this->forecast, $this->lastMonth, $this->daily]);

        return array_reduce($reads, fn (CarbonImmutable $oldest, CostRead $read): CarbonImmutable => $read->readAt->lessThan($oldest) ? $read->readAt : $oldest, $this->monthToDate->readAt);
    }

    /**
     * The daily totals in date order, every day of the month so far
     * (zero for a day Cost Explorer left out); null when not read.
     *
     * @return array<string, string>|null Y-m-d => amount
     */
    public function dailyTotals(): ?array
    {
        if ($this->daily === null || ! $this->daily->outcome->isOk()) {
            return null;
        }

        /** @var array<string, string> $days */
        $days = $this->daily->outcome->data;
        $series = [];

        for ($day = $this->today->startOfMonth(); $day->lessThanOrEqualTo($this->today); $day = $day->addDay()) {
            $series[$day->toDateString()] = $days[$day->toDateString()] ?? '0';
        }

        return $series;
    }
}
