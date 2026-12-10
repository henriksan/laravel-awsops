<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Concerns;

use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Filament\Pages\OpsPage;

/**
 * Writes an audit row each time the page is opened (Livewire's mount hook
 * for this trait; polling and other updates do not mount again). The
 * target is the page's app key on app-scoped pages (ScopedToApp).
 */
// Used by the console's pages as later work adds them.
// @phpstan-ignore trait.unused
trait AuditsPageViews
{
    abstract protected static function viewAuditAction(): AuditAction;

    public function mountAuditsPageViews(): void
    {
        // OpsPage (and ScopedToApp) name the target; any other component has none.
        $target = $this instanceof OpsPage ? $this->viewAuditTarget() : null;

        app(AuditLog::class)->record(static::viewAuditAction(), $target);
    }
}
