<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use LaravelAwsOps\Console\ConsolePermission;

/**
 * The console's own sign-in page, used only on its own domain
 * (ops.console.domain), where the host app's session does not reach:
 * Filament's email-and-password login, open only to users holding the View
 * permission (through Operators) instead of FilamentUser::canAccessPanel().
 *
 * A user without View gets the same "credentials do not match" error as a
 * wrong password, inside Filament's timebox, and is never signed in. Should
 * the user still end up signed in without View, they are signed out again,
 * the session is regenerated, and the same error is shown.
 */
class SignIn extends Login
{
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        $user = Filament::auth()->user();

        if ($user !== null && ! ConsolePermission::View->grantedTo($user)) {
            Filament::auth()->logout();
            session()->invalidate();
            session()->regenerateToken();

            $this->throwFailureValidationException();
        }

        return $response;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return ConsolePermission::View->grantedTo($user);
    }
}
