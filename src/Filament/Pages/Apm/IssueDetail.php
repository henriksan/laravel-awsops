<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;

/**
 * One issue: occurrences over the range, its latest occurrences and stack
 * trace, its activity, and resolve / ignore / reopen. The status buttons
 * show only with Operate and when the selected app's APM context offers
 * issue status (its ops.apm.write_connection; act:apm for a paired app). A change goes
 * through AppWrites: it needs a fresh step-up and is audited as
 * apm.issue_status with details `to` and `app` (refusals under `reason`):
 * refused (nothing written), or pending before the write and succeeded,
 * refused or failed after it.
 */
class IssueDetail extends ApmPage
{
    use ConfirmsStepUp;

    protected string $view = 'ops::pages.apm.issue';

    protected static ?string $title = 'Issue';

    protected static ?string $slug = 'application/issues/issue';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public int $issue = 0;

    public ?string $message = null;

    public function detail(): ReadOutcome
    {
        $issue = $this->issue;

        return $this->apmRead(static fn (AppConnection $connection, ApmQuery $query): ReadOutcome => $connection->apmIssue($issue, $query));
    }

    public function canOperate(): bool
    {
        return ConsolePermission::Operate->grantedTo();
    }

    /**
     * Whether status changes are offered at all: Operate, and the selected
     * app's APM context says it can change an issue's status (its write
     * connection and, for a paired app, act:apm).
     */
    public function offersStatusChanges(): bool
    {
        $context = $this->apmContext();

        return $this->canOperate() && $context->isOk() && ($context->data['issue_status'] ?? false) === true;
    }

    public function actionsUnlocked(): bool
    {
        return $this->offersStatusChanges() && $this->isSteppedUp();
    }

    /**
     * Resolve, ignore or reopen this issue on the selected app through
     * AppWrites: Operate, the status and write-connection check, then a
     * fresh step-up. The app performs it (in-process for this console, its
     * agent's act:apm for a paired app, audited there too).
     */
    public function setStatus(string $status): void
    {
        $this->message = null;
        $connection = $this->connection();

        if ($connection === null) {
            $this->message = 'There is no such app.';

            return;
        }

        $environment = $this->scope()->environment;
        $issue = $this->issue;
        $valid = in_array($status, IssuesRead::STATUSES, true);

        $result = app(AppWrites::class)->perform(
            $connection,
            AuditAction::IssueStatusChanged,
            ConsolePermission::Operate,
            target: "{$environment}#{$issue}",
            // Never an unchecked client value in the audit log.
            details: $valid ? ['to' => $status] : [],
            act: static fn (OperatorAct $act): ActResult => $connection->setIssueStatus($environment, $issue, $status, $act),
            check: fn (): ?string => match (true) {
                ! $valid => 'There is no such issue status.',
                ! $this->offersStatusChanges() => IssueStatus::NotConfigured,
                default => null,
            },
        );

        $this->message = $result->isSucceeded()
            ? (($result->data['previous'] ?? null) === $status ? "Already {$status}." : "Marked {$status}.")
            : $result->message;
    }

    /**
     * @param  array<string, mixed>  $data  IssuesRead::issue() data
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>}
     */
    public function chart(ApmScope $scope, array $data): array
    {
        return [
            'labels' => array_map($scope->bucketLabel(...), array_keys($data['series'])),
            'datasets' => [ApplicationOverview::bars('Occurrences', array_column($data['series'], 'call_count'), '#dc2626')],
        ];
    }

    public function timelineUrl(string $trace): string
    {
        return self::urlTo(RequestTimeline::class, ['trace' => $trace, ...$this->linkScope()]);
    }

    public function backUrl(): string
    {
        return self::urlTo(Issues::class, $this->linkScope());
    }
}
