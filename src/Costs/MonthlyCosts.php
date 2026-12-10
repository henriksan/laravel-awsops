<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Carbon\CarbonImmutable;

/**
 * The costs view's four Cost Explorer queries for the month of $now (UTC,
 * Cost Explorer's own day boundaries), each cached by CostExplorer:
 *
 * 1. month to date per service: [first of month, tomorrow), MONTHLY by SERVICE
 * 2. forecast of the rest of the month: [today, first of next month)
 * 3. last month per service: [first of last month, first of this month)
 * 4. the month's daily totals: [first of month, tomorrow), DAILY
 *
 * A refresh ($fresh) therefore costs four Cost Explorer requests (USD 0.04,
 * a few more if a result is paginated).
 */
final class MonthlyCosts
{
    public function __construct(private readonly CostExplorer $costExplorer) {}

    public function read(CarbonImmutable $now, bool $fresh = false): CostSnapshot
    {
        $today = $now->utc()->startOfDay();
        $tomorrow = $today->addDay();
        $monthStart = $today->startOfMonth();
        $nextMonthStart = $monthStart->addMonth();
        $lastMonthStart = $monthStart->subMonth();

        $monthToDate = $this->costExplorer->costByService($monthStart, $tomorrow, $fresh);

        if (! $monthToDate->outcome->isOk()) {
            // Without the month there is nothing to show: the other queries would fail the same way.
            return new CostSnapshot($today, $monthToDate, null, null, null, null);
        }

        $forecast = $this->costExplorer->forecast($today, $nextMonthStart, $fresh);
        $lastMonth = $this->costExplorer->costByService($lastMonthStart, $monthStart, $fresh);
        $daily = $this->costExplorer->dailyTotals($monthStart, $tomorrow, $fresh);

        /** @var array<string, string> $services */
        $services = $monthToDate->outcome->data;

        $report = CostReport::build(
            $today,
            $services,
            $forecast->outcome->isOk() ? (string) $forecast->outcome->data : null,
            $lastMonth->outcome->isOk() ? (array) $lastMonth->outcome->data : null,
        );

        return new CostSnapshot($today, $monthToDate, $forecast, $lastMonth, $daily, $report);
    }
}
