<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * Every route of the app over the range: calls, status classes, average and
 * p95; each links to its RouteDetail.
 */
class Requests extends ApmPage
{
    protected string $view = 'ops::pages.apm.requests';

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $title = 'Requests';

    protected static ?string $slug = 'application/requests';

    protected static ?int $navigationSort = 2;

    public function routeRows(): ReadOutcome
    {
        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmRoutes($query));
    }

    public function routeUrl(string $hash): string
    {
        return self::urlTo(RouteDetail::class, ['hash' => $hash, ...$this->linkScope()]);
    }
}
