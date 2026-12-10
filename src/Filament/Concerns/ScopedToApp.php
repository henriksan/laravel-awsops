<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Concerns;

use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Models\OpsApp;
use Livewire\Attributes\Locked;

/**
 * An app-scoped console page: it lives at {path}/{app}/{slug}, the app key
 * in the URL is the selection (SelectedApp) for the request that opens it
 * and for every Livewire update after, and an unknown key is a 404. The key
 * is locked: the browser cannot switch an open page to another app, and the
 * session's remembered app (another tab) never changes it either.
 *
 * Declare `use ScopedToApp;` before `use AuditsPageViews;`. Livewire does
 * not run trait mount hooks in declaration order, so the view audit's
 * target (the app key) comes from the same idempotent check either way.
 */
trait ScopedToApp
{
    #[Locked]
    public string $app = '';

    /** The key checked in this request (never sent to the browser). */
    private ?string $scopedAppChecked = null;

    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        // Filament's HasRoutes::routes, with the {app} segment in front.
        $middleware = Arr::wrap(static::getRouteMiddleware($panel));

        if ($configuration) {
            $middleware = [
                ...$middleware,
                "page-configuration:{$configuration->getKey()}",
            ];
        }

        Route::get('/{app}/'.static::getSlug($panel), static::class)
            ->middleware($middleware)
            ->withoutMiddleware(static::getWithoutRouteMiddleware($panel))
            ->where('app', OpsApp::routeKeyPattern())
            ->name(static::getRelativeRouteName($panel));
    }

    /**
     * The page's URL for the app in $parameters['app'], else the app this
     * request selected, else the operator's remembered app (self at first).
     *
     * @param  array<mixed>  $parameters
     */
    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        $selected = app(SelectedApp::class);
        $parameters['app'] ??= $selected->key() ?? $selected->remembered();

        return parent::getUrl($parameters, $isAbsolute, $panel, $tenant, $shouldGuessMissingParameters, $configuration);
    }

    /**
     * Runs before the page's own mount(). Livewire has already filled $app
     * from the URL's parameters by then, unchecked: the URL's key is
     * checked and selected here, so mount() reads that app or never runs.
     */
    public function initializeScopedToApp(): void
    {
        $key = self::scopedRouteAppKey();

        if ($key !== null) {
            $this->resolveScopedApp($key);
        }
    }

    public function mountScopedToApp(?string $app = null): void
    {
        $this->resolveScopedApp($app ?? self::scopedRouteAppKey());
    }

    /**
     * A Livewire update: the locked key from the page's checksummed
     * snapshot, checked when the page was opened, selects its app again.
     */
    public function hydrateScopedToApp(): void
    {
        if ($this->app !== '') {
            $this->scopedAppChecked = $this->app;
            app(SelectedApp::class)->select($this->app);
        }
    }

    protected function viewAuditTarget(): ?string
    {
        return $this->resolveScopedApp();
    }

    /**
     * The page's app: the given key (the URL's), else the one already
     * checked in this request, else $app as filled, else the remembered
     * one. Selects and remembers it; an unknown or reserved key is a 404
     * and changes nothing. Idempotent.
     */
    private function resolveScopedApp(?string $key = null): string
    {
        if ($key === null) {
            if ($this->scopedAppChecked !== null) {
                return $this->scopedAppChecked;
            }

            $key = $this->app;
        }

        if ($key === $this->scopedAppChecked) {
            return $key;
        }

        $selected = app(SelectedApp::class);

        if ($key === '') {
            $key = $selected->remembered();
        }

        abort_unless($selected->exists($key), 404);

        $this->app = $key;
        $this->scopedAppChecked = $key;
        $selected->select($key);
        $selected->remember($key);

        return $key;
    }

    /** The {app} parameter of the route serving this request, when it has one. */
    private static function scopedRouteAppKey(): ?string
    {
        $value = request()->route()?->parameter('app');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
