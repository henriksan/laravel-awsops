<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\Requirements;

/**
 * The selected app's own queues and failed jobs, read through its
 * AppConnection (in-process for this console, the signed agent API for a
 * paired app); retrying or forgetting a failed job goes through AppWrites
 * (Operate, a fresh step-up, audited here and, for a paired app, on the
 * app). Below: the queue depths of the app's AWS mapping (Redis), and
 * Laravel Horizon embedded from {path}/horizon for this console's own app
 * only. Reading needs View; Horizon's own actions need Operate and a
 * step-up taken here, valid five minutes (Http\Middleware\GuardHorizonWrites).
 * Labelled "Horizon" when Horizon is installed, "Queues" otherwise; the
 * URL stays {path}/{app}/queues.
 */
class Queues extends OpsPage
{
    use AuditsPageViews;
    use ConfirmsStepUp;
    use ScopedToApp;

    protected string $view = 'ops::pages.queues';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $slug = 'queues';

    protected static ?int $navigationSort = 45;

    protected Width|string|null $maxContentWidth = Width::Full;

    /** This request's read of the app's queues (each render reads once). */
    protected ?ReadOutcome $appQueuesOutcome = null;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewQueues;
    }

    public static function getNavigationLabel(): string
    {
        return self::label();
    }

    public function getTitle(): string
    {
        return self::label();
    }

    public static function label(): string
    {
        return Requirements::horizonInstalled() ? 'Horizon' : 'Queues';
    }

    public function horizonInstalled(): bool
    {
        return Requirements::horizonInstalled();
    }

    public function horizonUrl(): string
    {
        $path = config('horizon.path');

        return url(is_string($path) && $path !== '' ? $path : 'horizon');
    }

    public function canOperate(): bool
    {
        return ConsolePermission::Operate->grantedTo();
    }

    public function actionsUnlocked(): bool
    {
        return $this->canOperate() && $this->isSteppedUp();
    }

    /** Why no app is shown, or null when one is. */
    public function appProblem(): ?string
    {
        return app(CurrentApp::class)->problem();
    }

    public function appId(): ?string
    {
        return app(CurrentApp::class)->id();
    }

    /** The current app's queue depths, or null when no app is shown. */
    public function depths(): ?ReadOutcome
    {
        return $this->reads()->queueDepths()?->read();
    }

    /** True when the selected app is this console's own. */
    public function isLocalApp(): bool
    {
        return $this->connection()?->isLocal() ?? false;
    }

    /** The selected app's display name. */
    public function appName(): string
    {
        return $this->connection()?->name() ?? $this->app;
    }

    /** The selected app's own queues and failed jobs (the QueueReader shape). */
    public function appQueues(): ReadOutcome
    {
        return $this->appQueuesOutcome ??= $this->connection()?->queues()
            ?? ReadOutcome::unavailable("There is no app {$this->app}.");
    }

    public function retryFailedJob(string $id): void
    {
        $this->actOnFailedJob($id, AuditAction::AppQueueRetry);
    }

    public function forgetFailedJob(string $id): void
    {
        $this->actOnFailedJob($id, AuditAction::AppQueueForget);
    }

    private function actOnFailedJob(string $id, AuditAction $action): void
    {
        $connection = $this->connection();

        if ($connection === null) {
            $this->notify(ActResult::refused("There is no app {$this->app}."));

            return;
        }

        $valid = preg_match(AppActs::FailedJobIdPattern, $id) === 1;

        $result = app(AppWrites::class)->perform(
            $connection,
            $action,
            ConsolePermission::Operate,
            // Never an unchecked client value in the audit log.
            target: $valid ? $id : null,
            details: [],
            act: static fn (OperatorAct $act): ActResult => $action === AuditAction::AppQueueRetry
                ? $connection->retryFailedJob($id, $act)
                : $connection->forgetFailedJob($id, $act),
            check: static fn (): ?string => $valid ? null : 'Not a failed job id.',
        );

        $this->appQueuesOutcome = null;
        $this->notify($result);
    }

    private function notify(ActResult $result): void
    {
        $notification = Notification::make()->body($result->message);

        if ($result->isSucceeded()) {
            $notification->title('Done')->success();
        } else {
            $notification->title($result->isRefused() ? 'Refused' : 'Failed')->danger()->persistent();
        }

        $notification->send();
    }
}
