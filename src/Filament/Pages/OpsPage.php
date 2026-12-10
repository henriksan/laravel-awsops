<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use Filament\Pages\Page;
use LaravelAwsOps\Connections\AppConnections;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Console\ConsoleReads;
use LaravelAwsOps\Contracts\AppConnection;

/**
 * Base of every console page: readable with the View permission. The
 * panel's auth middleware (AuthenticateOperator, EnsureOperatorMfa) runs
 * first, on every request and Livewire update.
 */
abstract class OpsPage extends Page
{
    public static function canAccess(): bool
    {
        return ConsolePermission::View->grantedTo();
    }

    /** The current app's collectors. */
    protected function reads(): ConsoleReads
    {
        return app(ConsoleReads::class);
    }

    /** The audit target of a page view: none here, the app key on app-scoped pages. */
    protected function viewAuditTarget(): ?string
    {
        return null;
    }

    /** The selected app's connection; this console's own on global pages. */
    protected function connection(): ?AppConnection
    {
        return app(AppConnections::class)->selected();
    }
}
