<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * The month's figures computed from the Cost Explorer reads, all exact
 * decimals (rounded to cents only when shown).
 *
 * - Month to date: the sum of every service so far this month.
 * - Month estimate: month to date plus Cost Explorer's forecast of the rest
 *   of the month; without a forecast (too little history, or the forecast
 *   call failed), the linear projection of the total.
 * - Per service, the linear projection only (a forecast per service would
 *   cost a Cost Explorer request each): month to date × days in month ÷ days
 *   elapsed, where today counts as a full day elapsed (on the 10th of a
 *   30-day month: × 30 ÷ 10).
 * - Services below USD 0.01 (either sign: credits count) in all three
 *   columns are summed into "Other".
 */
final readonly class CostReport
{
    public const string OtherLabel = 'Other';

    /** Below this in every column a service goes into "Other". */
    public const string OtherThreshold = '0.01';

    /** The scale of the projections before display rounding. */
    private const int Scale = 10;

    /**
     * @param  list<ServiceCost>  $services  by estimated month, largest first; "Other" last
     */
    public function __construct(
        public CarbonImmutable $monthStart,
        public int $daysInMonth,
        public int $daysElapsed,
        public BigDecimal $monthToDate,
        public BigDecimal $estimatedMonth,
        public bool $estimateIsForecast,
        public ?BigDecimal $forecastRemainder,
        public ?BigDecimal $lastMonth,
        public array $services,
        public ServiceCost $totals,
    ) {}

    /**
     * @param  array<string, string>  $monthToDate  service => amount
     * @param  string|null  $forecastRemainder  Cost Explorer's forecast from today to the end of the month; null: none
     * @param  array<string, string>|null  $lastMonth  service => amount; null: not read
     */
    public static function build(CarbonImmutable $today, array $monthToDate, ?string $forecastRemainder, ?array $lastMonth): self
    {
        $monthStart = $today->startOfMonth();
        $daysInMonth = $today->daysInMonth;
        $daysElapsed = $today->day;

        $rows = [];

        foreach (array_unique([...array_map('strval', array_keys($monthToDate)), ...array_map('strval', array_keys($lastMonth ?? []))]) as $service) {
            $soFar = BigDecimal::of($monthToDate[$service] ?? '0');

            $rows[] = new ServiceCost(
                service: $service,
                monthToDate: $soFar,
                estimatedMonth: self::project($soFar, $daysInMonth, $daysElapsed),
                lastMonth: $lastMonth === null ? null : BigDecimal::of($lastMonth[$service] ?? '0'),
            );
        }

        [$shown, $other] = self::splitOther($rows, $lastMonth !== null);

        usort($shown, fn (ServiceCost $a, ServiceCost $b): int => $b->estimatedMonth->compareTo($a->estimatedMonth) ?: strcmp($a->service, $b->service));

        if ($other !== null) {
            $shown[] = $other;
        }

        $totals = self::sum('Total', $rows, $lastMonth !== null);
        $remainder = $forecastRemainder === null ? null : BigDecimal::of($forecastRemainder);

        return new self(
            monthStart: $monthStart,
            daysInMonth: $daysInMonth,
            daysElapsed: $daysElapsed,
            monthToDate: $totals->monthToDate,
            estimatedMonth: $remainder === null ? self::project($totals->monthToDate, $daysInMonth, $daysElapsed) : $totals->monthToDate->plus($remainder),
            estimateIsForecast: $remainder !== null,
            forecastRemainder: $remainder,
            lastMonth: $totals->lastMonth,
            services: $shown,
            totals: $totals,
        );
    }

    /** The month estimate minus last month; null without last month. */
    public function changeFromLastMonth(): ?BigDecimal
    {
        return $this->lastMonth === null ? null : $this->estimatedMonth->minus($this->lastMonth);
    }

    private static function project(BigDecimal $soFar, int $daysInMonth, int $daysElapsed): BigDecimal
    {
        return $soFar->multipliedBy($daysInMonth)->dividedBy(max(1, $daysElapsed), self::Scale, RoundingMode::HalfUp);
    }

    /**
     * @param  list<ServiceCost>  $rows
     * @return array{0: list<ServiceCost>, 1: ServiceCost|null}
     */
    private static function splitOther(array $rows, bool $withLastMonth): array
    {
        $threshold = BigDecimal::of(self::OtherThreshold);
        $shown = [];
        $small = [];

        foreach ($rows as $row) {
            $isSmall = $row->monthToDate->abs()->isLessThan($threshold)
                && $row->estimatedMonth->abs()->isLessThan($threshold)
                && ($row->lastMonth === null || $row->lastMonth->abs()->isLessThan($threshold));

            if ($isSmall) {
                $small[] = $row;
            } else {
                $shown[] = $row;
            }
        }

        return [$shown, $small === [] ? null : self::sum(self::OtherLabel, $small, $withLastMonth)];
    }

    /**
     * @param  list<ServiceCost>  $rows
     */
    private static function sum(string $label, array $rows, bool $withLastMonth): ServiceCost
    {
        $monthToDate = BigDecimal::zero();
        $estimated = BigDecimal::zero();
        $last = BigDecimal::zero();

        foreach ($rows as $row) {
            $monthToDate = $monthToDate->plus($row->monthToDate);
            $estimated = $estimated->plus($row->estimatedMonth);
            $last = $last->plus($row->lastMonth ?? BigDecimal::zero());
        }

        return new ServiceCost($label, $monthToDate, $estimated, $withLastMonth ? $last : null);
    }
}
