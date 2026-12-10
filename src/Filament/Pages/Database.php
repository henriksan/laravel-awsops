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
 * The selected app's own database connection (driver, server version,
 * size, slowest statements) read through its AppConnection, and below it
 * the Aurora cluster of the app's AWS mapping: state and the last hour's
 * metrics.
 */
class Database extends OpsPage
{
    use AuditsPageViews;
    use ScopedToApp;

    protected string $view = 'ops::pages.database';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $title = 'Database';

    protected static ?string $slug = 'database';

    protected static ?int $navigationSort = 30;

    /** This request's read of the app's database (each render reads once). */
    protected ?ReadOutcome $appDatabaseOutcome = null;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewDatabase;
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    /**
     * Null without an app. The metrics are read even when the cluster is
     * not (each refused read shows on its own); without a configured
     * cluster neither is asked.
     *
     * @return array{cluster: ReadOutcome, metrics: ?ReadOutcome}|null
     */
    public function status(): ?array
    {
        $aurora = $this->reads()->aurora();
        $app = app(CurrentApp::class)->app();

        if ($aurora === null || $app === null) {
            return null;
        }

        $cluster = $aurora->cluster();

        return [
            'cluster' => $cluster,
            'metrics' => $app->auroraCluster === null ? null : $aurora->metrics($cluster->isOk() ? $cluster->data : null),
        ];
    }

    /** The selected app's display name. */
    public function appName(): string
    {
        return $this->connection()?->name() ?? $this->app;
    }

    /** The selected app's own database connection (the DatabaseReader shape). */
    public function appDatabase(): ReadOutcome
    {
        return $this->appDatabaseOutcome ??= $this->connection()?->database()
            ?? ReadOutcome::unavailable("There is no app {$this->app}.");
    }
}
