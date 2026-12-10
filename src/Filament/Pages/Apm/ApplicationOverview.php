<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * An app at a glance: requests by status class, p95, exceptions, jobs, and
 * the slowest routes and queries (Nightwatch's dashboard).
 */
class ApplicationOverview extends ApmPage
{
    protected string $view = 'ops::pages.apm.overview';

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Application overview';

    protected static ?string $slug = 'application';

    protected static ?int $navigationSort = 1;

    /** Card colours, Nightwatch's: grey for the ordinary, amber and red for trouble. */
    public const string OK = '#a1a1aa';

    public const string WARN = '#f59e0b';

    public const string BAD = '#e11d48';

    public const string LINE = '#71717a';

    public function overview(): ReadOutcome
    {
        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmOverview($query));
    }

    /**
     * The Chart.js data of the overview's charts.
     *
     * @param  array<string, mixed>  $data  OverviewRead's data
     * @return array<string, array{labels: list<string>, datasets: list<array<string, mixed>>}>
     */
    public function charts(ApmScope $scope, array $data): array
    {
        $labels = array_map($scope->bucketLabel(...), array_keys($data['requests']));

        return [
            'requests' => ['labels' => $labels, 'datasets' => [
                self::bars('1/2/3xx', array_column($data['requests'], 'success_count'), self::OK),
                self::bars('4xx', array_column($data['requests'], 'client_error_count'), self::WARN),
                self::bars('5xx', array_column($data['requests'], 'server_error_count'), self::BAD),
            ]],
            'duration' => ['labels' => $labels, 'datasets' => [
                self::line('Avg (ms)', array_column($data['requests'], 'avg_ms'), self::LINE),
                self::line('p95 (ms)', array_column($data['requests'], 'p95_ms'), self::WARN),
            ]],
            'exceptions' => ['labels' => $labels, 'datasets' => [
                self::bars('Exceptions', array_column($data['exceptions'], 'call_count'), self::BAD),
            ]],
            'jobs' => ['labels' => $labels, 'datasets' => [
                self::bars('Processed', array_column($data['jobs'], 'processed_count'), self::OK),
                self::bars('Released', array_column($data['jobs'], 'released_count'), self::WARN),
                self::bars('Failed', array_column($data['jobs'], 'failed_count'), self::BAD),
            ]],
        ];
    }

    /**
     * Chart.js options of a dashboard card's chart: no legend (the card shows
     * the figures), no time labels (the card shows the range's ends), a
     * light value axis; the tooltip still names each bucket.
     *
     * @return array<string, mixed>
     */
    public static function cardChartOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'x' => ['display' => false],
                'y' => ['border' => ['display' => false], 'grid' => ['color' => 'rgba(127, 127, 127, 0.15)'], 'ticks' => ['maxTicksLimit' => 4]],
            ],
            'datasets' => ['bar' => ['borderRadius' => 2, 'categoryPercentage' => 0.9, 'barPercentage' => 0.9]],
        ];
    }

    /**
     * @param  list<int|float|null>  $values
     * @return array<string, mixed>
     */
    public static function bars(string $label, array $values, string $color): array
    {
        return ['label' => $label, 'data' => $values, 'backgroundColor' => $color, 'borderColor' => $color, 'stack' => 'total'];
    }

    /**
     * @param  list<int|float|null>  $values
     * @return array<string, mixed>
     */
    public static function line(string $label, array $values, string $color): array
    {
        return ['label' => $label, 'data' => $values, 'borderColor' => $color, 'backgroundColor' => $color, 'spanGaps' => true, 'pointRadius' => 0, 'tension' => 0.2];
    }
}
