<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use Filament\Panel;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview;

/**
 * The console's root: opens the Application overview when APM is
 * configured (ops.apm.connection), else Nodes. Not in the menu. The panel's
 * auth middleware (sign-in, View permission, MFA) runs before the redirect.
 */
class Overview extends OpsPage
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Overview';

    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    public function mount(): void
    {
        $this->redirect(NightOwlDatabase::isConfigured() ? ApplicationOverview::getUrl() : Nodes::getUrl());
    }
}
