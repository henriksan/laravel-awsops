<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;

/**
 * The app's issues last seen in the range: grouped exceptions and threshold
 * breaches, filtered by status; each links to its IssueDetail.
 */
class Issues extends ApmPage
{
    protected string $view = 'ops::pages.apm.issues';

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-bug-ant';

    protected static ?string $title = 'Issues';

    protected static ?string $slug = 'application/issues';

    protected static ?int $navigationSort = 3;

    /** open, resolved, ignored or all. */
    #[Url]
    public string $status = 'open';

    public function issueRows(): ReadOutcome
    {
        // An unknown status shows all, as before, and is never sent.
        $status = in_array($this->status, IssuesRead::STATUSES, true) ? $this->status : null;

        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmIssues($query, $status));
    }

    /** @return array<string, string> */
    public function statusOptions(): array
    {
        return ['open' => 'Open', 'resolved' => 'Resolved', 'ignored' => 'Ignored', 'all' => 'All'];
    }

    public function issueUrl(int $id): string
    {
        return self::urlTo(IssueDetail::class, ['issue' => $id, ...$this->linkScope()]);
    }
}
