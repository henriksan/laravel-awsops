<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;

/**
 * One route: its figures and charts over the range, and its most recent
 * requests, each linking to its RequestTimeline. Reached from Requests.
 */
class RouteDetail extends ApmPage
{
    protected string $view = 'ops::pages.apm.route';

    protected static ?string $title = 'Route';

    protected static ?string $slug = 'application/requests/route';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $hash = '';

    public function detail(): ReadOutcome
    {
        // The rollups' group hash is 32 hex characters; anything else matches nothing.
        if (preg_match('/^[0-9a-f]{32}$/', $this->hash) !== 1) {
            return ReadOutcome::ok(null);
        }

        $hash = $this->hash;

        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmRoute($hash, $query));
    }

    /**
     * @param  array<string, mixed>  $data  RequestsRead::route() data
     * @return array<string, array{labels: list<string>, datasets: list<array<string, mixed>>}>
     */
    public function charts(ApmScope $scope, array $data): array
    {
        $labels = array_map($scope->bucketLabel(...), array_keys($data['series']));

        return [
            'requests' => ['labels' => $labels, 'datasets' => [
                ApplicationOverview::bars('2xx/3xx', array_column($data['series'], 'success_count'), '#16a34a'),
                ApplicationOverview::bars('4xx', array_column($data['series'], 'client_error_count'), '#f59e0b'),
                ApplicationOverview::bars('5xx', array_column($data['series'], 'server_error_count'), '#dc2626'),
            ]],
            'duration' => ['labels' => $labels, 'datasets' => [
                ApplicationOverview::line('p95 (ms)', array_column($data['series'], 'p95_ms'), '#6366f1'),
            ]],
        ];
    }

    public function timelineUrl(string $trace): string
    {
        return self::urlTo(RequestTimeline::class, ['trace' => $trace, ...$this->linkScope()]);
    }

    public function backUrl(): string
    {
        return self::urlTo(Requests::class, $this->linkScope());
    }
}
