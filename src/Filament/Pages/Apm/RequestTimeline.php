<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use Illuminate\Support\Str;
use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;

/**
 * One request and what its execution recorded, in time order: queries,
 * cache, outgoing requests, log lines and exceptions. Reached from a
 * RouteDetail's recent requests.
 */
class RequestTimeline extends ApmPage
{
    protected string $view = 'ops::pages.apm.timeline';

    protected static ?string $title = 'Request';

    protected static ?string $slug = 'application/requests/trace';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $trace = '';

    public function timeline(): ReadOutcome
    {
        if (! Str::isUuid($this->trace)) {
            return ReadOutcome::ok(null);
        }

        $trace = $this->trace;

        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmTimeline($trace, $query->environment));
    }

    public function backUrl(): string
    {
        return self::urlTo(Requests::class, $this->linkScope());
    }
}
