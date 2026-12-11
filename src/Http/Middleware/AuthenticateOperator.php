<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Filament\ConsolePanelProvider;

/**
 * Filament's Authenticate with the console's own gate: the View permission
 * through Operators, instead of FilamentUser::canAccessPanel(). A guest is
 * sent to signInUrl(), or answered 401 when there is none.
 */
class AuthenticateOperator extends Authenticate
{
    /**
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $guard = Filament::auth();

        if (! $guard->check()) {
            $this->unauthenticated($request, $guards);
        }

        $this->auth->shouldUse(Filament::getAuthGuard());

        $user = $guard->user();

        abort_unless($user !== null && ConsolePermission::View->grantedTo($user), 403);
    }

    /**
     * Never falls back to the framework's own "login" redirect: without a
     * sign-in URL a guest gets 401, not a missing-route error.
     *
     * @param  array<string>  $guards
     *
     * @throws AuthenticationException
     */
    protected function unauthenticated($request, array $guards): never
    {
        $signIn = self::signInUrl();

        if ($signIn === null && ! $request->expectsJson()) {
            abort(401);
        }

        throw new AuthenticationException('Unauthenticated.', $guards, $request->expectsJson() ? null : $signIn);
    }

    /** @param  Request  $request  untyped, as Filament's Authenticate::redirectTo() declares it */
    protected function redirectTo($request): ?string
    {
        return self::signInUrl();
    }

    /**
     * Where a guest signs in: the panel's own sign-in page when it has one,
     * else the host's "login" route, else nowhere (null: answer 401).
     */
    public static function signInUrl(): ?string
    {
        $panelLogin = Filament::getPanel(ConsolePanelProvider::PanelId)?->getLoginUrl();

        if (is_string($panelLogin) && $panelLogin !== '') {
            return $panelLogin;
        }

        return Route::has('login') ? route('login') : null;
    }
}
