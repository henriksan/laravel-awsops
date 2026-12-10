<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * What is running or waiting in the current app: its queue depths per
 * connection and prefix, polled every 15 s.
 */
class RunningItems extends OpsPage
{
    use AuditsPageViews;
    use ScopedToApp;

    protected string $view = 'ops::pages.running-items';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $title = 'Running items';

    protected static ?string $slug = 'running-items';

    protected static ?int $navigationSort = 50;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewRunningItems;
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    /**
     * @return ReadOutcome|null data: list<\LaravelAwsOps\Queues\QueueDepth>; null without an app
     */
    public function queues(): ?ReadOutcome
    {
        return $this->reads()->queueDepths()?->read();
    }
}
