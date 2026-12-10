<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament;

use Illuminate\Contracts\View\Factory as ViewFactory;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Fleet\AppRegistry;
use LaravelAwsOps\Models\OpsApp;
use Throwable;

/**
 * The top bar's app switcher: this console first, then every paired app,
 * each linking to the same app-scoped page for that app (Queues from a
 * global page). Reads the registry only: it never calls an app.
 */
final class AppSwitcher
{
    private const string ViewPath = __DIR__.'/../../resources/views/partials/app-switcher.blade.php';

    /**
     * @param  array<array-key, mixed>  $scopes  the render hook's scopes: the page class first
     */
    public static function render(array $scopes = []): string
    {
        $target = self::target($scopes);
        $selected = app(SelectedApp::class);
        $current = $selected->key() ?? $selected->remembered();
        $entries = [];

        foreach (self::apps() as $app) {
            if (in_array($app->key, OpsApp::RouteReservedKeys, true)) {
                continue;
            }

            $status = $app->status;

            $entries[] = [
                'key' => $app->key,
                'name' => $app->name,
                'environment' => $app->environment,
                'status' => $status->label(),
                'color' => $status->color(),
                'url' => $target::getUrl(['app' => $app->key], panel: ConsolePanelProvider::PanelId),
                'current' => $app->key === $current,
            ];
        }

        $active = null;

        foreach ($entries as $entry) {
            if ($entry['current']) {
                $active = $entry;

                break;
            }
        }

        // The package's own partial (ops::partials.app-switcher), by path.
        return app(ViewFactory::class)->file(self::ViewPath, ['entries' => $entries, 'active' => $active])->render();
    }

    /**
     * The first app-scoped page among the scopes or the current route, else Queues.
     *
     * @param  array<array-key, mixed>  $scopes
     * @return class-string
     */
    private static function target(array $scopes): string
    {
        // The top bar passes no scopes: the page this request serves, then.
        try {
            $scopes[] = request()->route()?->getControllerClass();
        } catch (Throwable) {
            // No route: the scopes alone.
        }

        foreach ($scopes as $scope) {
            if (is_string($scope) && class_exists($scope) && in_array(ScopedToApp::class, class_uses_recursive($scope), true)) {
                return $scope;
            }
        }

        return Queues::class;
    }

    /**
     * @return list<OpsApp>
     */
    private static function apps(): array
    {
        $registry = app(AppRegistry::class);

        try {
            return $registry->entries();
        } catch (Throwable) {
            // No registry table (yet): this console only.
        }

        try {
            return [$registry->selfEntry()];
        } catch (Throwable) {
            return [];
        }
    }
}
