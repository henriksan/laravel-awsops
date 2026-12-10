<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * An Application page that is one Breakdown: a stacked chart of its
 * counters, totals, and its groups with their counts and durations.
 */
abstract class BreakdownPage extends ApmPage
{
    protected string $view = 'ops::pages.apm.breakdown';

    abstract public function breakdown(): Breakdown;

    public function data(): ReadOutcome
    {
        $type = $this->breakdown()->type;

        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmBreakdown($type, $query));
    }

    /**
     * @param  array<string, mixed>  $data  BreakdownRead data
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>}
     */
    public function chart(ApmScope $scope, array $data): array
    {
        $datasets = [];

        foreach ($this->breakdown()->chart as $column => [$label, $color]) {
            $datasets[] = ApplicationOverview::bars($label, array_column($data['series'], $column), $color);
        }

        return ['labels' => array_map($scope->bucketLabel(...), array_keys($data['series'])), 'datasets' => $datasets];
    }
}
