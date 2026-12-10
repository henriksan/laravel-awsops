<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Logs\LogQuery;
use LaravelAwsOps\Logs\LogsInsights;
use LaravelAwsOps\Logs\QueryTemplate;
use LaravelAwsOps\Logs\TimeRange;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * CloudWatch Logs Insights over the current app's log groups, through fixed
 * templates, at most LogsInsights::MaxRangeHours back. Opening the page and
 * every query are audited (template and range; never the free text).
 * Results are not kept in the component's state: they live for the request
 * that ran the query.
 */
class Logs extends OpsPage
{
    use AuditsPageViews;
    use ScopedToApp;

    protected string $view = 'ops::pages.logs';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $title = 'Logs';

    protected static ?string $slug = 'logs';

    protected static ?int $navigationSort = 20;

    public string $service = '';

    public string $template = 'errors';

    public string $range = '1h';

    public string $text = '';

    public string $task = '';

    protected ?ReadOutcome $outcome = null;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewLogs;
    }

    public function mount(): void
    {
        $this->service = array_key_first($this->serviceOptions()) ?? '';
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    public function run(AuditLog $audit): void
    {
        $this->task = strtolower(trim($this->task));

        $this->validate([
            'service' => ['required', Rule::in(array_keys($this->serviceOptions()))],
            'template' => ['required', Rule::enum(QueryTemplate::class)],
            'range' => ['required', Rule::enum(TimeRange::class)],
            'text' => ['nullable', 'string', 'max:'.LogQuery::MaxTextLength],
            'task' => ['nullable', 'regex:/^[a-f0-9]{32}$/'],
        ], ['task.regex' => 'A task id is 32 hex characters (see Nodes).']);

        $insights = $this->reads()->insights();

        if ($insights === null) {
            return;
        }

        $to = CarbonImmutable::now();
        $from = $to->subMinutes(TimeRange::from($this->range)->minutes());

        $this->outcome = $insights->query(
            $this->service,
            QueryTemplate::from($this->template),
            $from,
            $to,
            $this->text,
            $this->task === '' ? null : $this->task,
        );

        // Template and range only: the free text may hold anything, so it is never stored.
        $audit->record(AuditAction::QueryLogs, $this->service, array_filter([
            'app' => app(CurrentApp::class)->id(),
            'template' => $this->template,
            'range' => $this->range,
            'task' => $this->task === '' ? null : $this->task,
            'result' => $this->outcome->state->value,
            'rows' => $this->outcome->isOk() ? count($this->outcome->data->lines) : null,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * @return ReadOutcome|null data: \LaravelAwsOps\Logs\LogResult
     */
    public function outcome(): ?ReadOutcome
    {
        return $this->outcome;
    }

    public function maxRangeHours(): int
    {
        return LogsInsights::MaxRangeHours;
    }

    /**
     * The current app's services with a log group.
     *
     * @return array<string, string> key => label
     */
    public function serviceOptions(): array
    {
        $app = app(CurrentApp::class)->app();

        return $app === null ? [] : array_map(fn (array $source): string => $source['label'], LiveTail::sources($app));
    }
}
