<?php

declare(strict_types=1);

namespace LaravelAwsOps\Console;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Http\Middleware\EnsureOperator;
use LaravelAwsOps\Http\Middleware\EnsureOperatorMfa;
use LaravelAwsOps\Http\Middleware\GuardHorizonWrites;
use LaravelAwsOps\Support\Requirements;

/**
 * Laravel Horizon, when the host has it, moves under the console: its
 * dashboard at {path}/horizon on the console's domain, behind the console's
 * sign-in (View permission) and MFA check, with its writes guarded by
 * GuardHorizonWrites (Operate and a fresh step-up, audited). Without Horizon
 * nothing here runs. Horizon is named by string only, so nothing depends on
 * it being installed.
 */
final class HorizonWiring
{
    public const string MiddlewareGroup = 'horizon';

    /**
     * Horizon's route middleware: the console's guards, in order.
     *
     * @return list<string>
     */
    public static function middleware(): array
    {
        return ['web', EnsureOperator::class, EnsureOperatorMfa::class, GuardHorizonWrites::class];
    }

    /**
     * Rewrites Horizon's config. Runs in register(), before Horizon's own
     * provider reads it to register its routes.
     */
    public static function configure(Repository $config): void
    {
        if (! Requirements::horizonInstalled()) {
            return;
        }

        $domain = $config->get('ops.console.domain');

        $config->set([
            'horizon.path' => ConsolePanelProvider::path().'/horizon',
            'horizon.domain' => is_string($domain) && $domain !== '' ? $domain : null,
            'horizon.middleware' => self::middleware(),
        ]);
    }

    /**
     * Horizon's gate and middleware group. Horizon puts Laravel Sentinel
     * first in its "horizon" group, which refuses requests through a load
     * balancer under APP_ENV=local before the console's checks run; the
     * group is redefined as exactly the console's guards.
     */
    public static function boot(Router $router): void
    {
        if (! Requirements::horizonInstalled()) {
            return;
        }

        $router->middlewareGroup(self::MiddlewareGroup, self::middleware());

        $auth = [Requirements::HorizonClass, 'auth'];

        if (is_callable($auth)) {
            call_user_func($auth, [self::class, 'authorize']);
        }
    }

    /** Horizon's own gate: the View permission, through Operators. */
    public static function authorize(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && ConsolePermission::View->grantedTo($user);
    }
}
