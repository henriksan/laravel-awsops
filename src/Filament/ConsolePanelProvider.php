<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament;

use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use LaravelAwsOps\Contracts\Integrations;
use LaravelAwsOps\Filament\Fleet\LocalFleetRow;
use LaravelAwsOps\Filament\Pages\Alarms;
use LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview;
use LaravelAwsOps\Filament\Pages\Apm\CacheKeys;
use LaravelAwsOps\Filament\Pages\Apm\Commands;
use LaravelAwsOps\Filament\Pages\Apm\IssueDetail;
use LaravelAwsOps\Filament\Pages\Apm\Issues;
use LaravelAwsOps\Filament\Pages\Apm\Jobs;
use LaravelAwsOps\Filament\Pages\Apm\OutgoingRequests;
use LaravelAwsOps\Filament\Pages\Apm\Queries;
use LaravelAwsOps\Filament\Pages\Apm\Requests;
use LaravelAwsOps\Filament\Pages\Apm\RequestTimeline;
use LaravelAwsOps\Filament\Pages\Apm\RouteDetail;
use LaravelAwsOps\Filament\Pages\Apm\ScheduledTasks;
use LaravelAwsOps\Filament\Pages\Apps;
use LaravelAwsOps\Filament\Pages\Artisan;
use LaravelAwsOps\Filament\Pages\Audit;
use LaravelAwsOps\Filament\Pages\Auth\SignIn;
use LaravelAwsOps\Filament\Pages\Cache;
use LaravelAwsOps\Filament\Pages\Costs;
use LaravelAwsOps\Filament\Pages\Database;
use LaravelAwsOps\Filament\Pages\Fleet;
use LaravelAwsOps\Filament\Pages\InfraMode;
use LaravelAwsOps\Filament\Pages\LiveLogs;
use LaravelAwsOps\Filament\Pages\Logs;
use LaravelAwsOps\Filament\Pages\Nodes;
use LaravelAwsOps\Filament\Pages\Overview;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Filament\Pages\RunningItems;
use LaravelAwsOps\Filament\Pages\Secrets;
use LaravelAwsOps\Filament\Pages\Settings;
use LaravelAwsOps\Http\Middleware\AuthenticateOperator;
use LaravelAwsOps\Http\Middleware\EnsureOperatorMfa;

/**
 * The ops console: a Filament panel at ops.console.path. Registered by
 * OpsServiceProvider only while the console role is on and its packages
 * are installed. Every page needs the View permission (through Operators,
 * no FilamentUser) and a second-factor check in this session.
 */
final class ConsolePanelProvider extends PanelProvider
{
    public const string PanelId = 'ops';

    /**
     * The console's pages, in menu order. Later work extends this list.
     *
     * @var list<class-string<Pages\OpsPage>>
     */
    public const array Pages = [
        Overview::class,
        Nodes::class,
        InfraMode::class,
        Secrets::class,
        Settings::class,
        Alarms::class,
        Logs::class,
        LiveLogs::class,
        Database::class,
        Costs::class,
        Cache::class,
        Queues::class,
        Artisan::class,
        RunningItems::class,
        Audit::class,
        Apps::class,
        Fleet::class,
        ApplicationOverview::class,
        Requests::class,
        RouteDetail::class,
        RequestTimeline::class,
        Issues::class,
        IssueDetail::class,
        Jobs::class,
        Commands::class,
        ScheduledTasks::class,
        Queries::class,
        CacheKeys::class,
        OutgoingRequests::class,
    ];

    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->id(self::PanelId)
            ->path(self::path())
            ->brandName('Ops')
            ->globalSearch(false)
            ->spa(false)
            ->authGuard(self::guard())
            ->colors(['primary' => Color::Red])
            ->pages(self::Pages)
            ->livewireComponents([LocalFleetRow::class])
            ->renderHook(PanelsRenderHook::PAGE_HEADER_ACTIONS_AFTER, static fn (array $scopes = []): string => self::helpLink($scopes))
            ->renderHook(PanelsRenderHook::TOPBAR_START, static fn (array $scopes = []): string => AppSwitcher::render($scopes))
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                // Present on Laravel 12 and 13 (PreventRequestForgery is 13 only).
                ValidateCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // Persistent: Livewire updates (polling, actions) pass them again.
            ->authMiddleware([
                AuthenticateOperator::class,
                EnsureOperatorMfa::class,
            ], isPersistent: true);

        // On its own domain the host's session does not reach: the console
        // signs in on its own page there. Without a domain there is none.
        $domain = self::domain();

        if ($domain !== null) {
            $panel = $panel->domain($domain)->login(SignIn::class);
        }

        return $panel;
    }

    /** ops.console.domain, or null when the console has no domain of its own. */
    public static function domain(): ?string
    {
        $domain = config('ops.console.domain');

        return is_string($domain) && trim($domain) !== '' ? trim($domain) : null;
    }

    /** ops.console.path, without surrounding slashes; "ops" when unusable. */
    public static function path(): string
    {
        $path = config('ops.console.path');
        $path = is_string($path) ? trim($path, '/') : '';

        return $path !== '' ? $path : 'ops';
    }

    /** The console's URL: https://{domain}/{path} with a domain, url($path) without. */
    public static function consoleUrl(): string
    {
        $domain = self::domain();

        if ($domain !== null) {
            return 'https://'.$domain.'/'.self::path();
        }

        return url(self::path());
    }

    /** The operators' guard: ops.operators.guard, else the app's default guard. */
    public static function guard(): string
    {
        foreach ([config('ops.operators.guard'), config('auth.defaults.guard')] as $guard) {
            if (is_string($guard) && $guard !== '') {
                return $guard;
            }
        }

        return 'web';
    }

    /**
     * @param  array<array-key, mixed>  $scopes  the render hook's scopes: the page class first
     */
    private static function helpLink(array $scopes): string
    {
        $page = null;

        foreach ($scopes as $scope) {
            if (is_string($scope) && is_subclass_of($scope, Pages\OpsPage::class)) {
                $page = $scope;

                break;
            }
        }

        if ($page === null) {
            return '';
        }

        $url = app(Integrations::class)->helpUrl(class_basename($page));

        // Only http(s): a host hook never gets to put a javascript: URL here.
        if (! is_string($url) || preg_match('#\Ahttps?://#i', $url) !== 1) {
            return '';
        }

        return '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" class="fi-link">Help</a>';
    }
}
