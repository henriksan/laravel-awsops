<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Http\Controllers\MfaChallengeController;
use LaravelAwsOps\Http\Controllers\StepUpPasskeyController;
use LaravelAwsOps\Http\Middleware\EnsureOperator;
use LaravelAwsOps\Http\Middleware\EnsureOperatorMfa;

/*
| The console's routes outside the Filament panel: the second-factor
| challenge at {path}-mfa and the passkey step-up under it. Loaded only
| while the console role is on. With ops.console.domain they answer only
| on that host, like the panel.
*/

$routes = static function (): void {
    Route::middleware(['web', EnsureOperator::class])
        ->prefix(ConsolePanelProvider::path().'-mfa')
        ->name('ops.console.')
        ->group(static function (): void {
            Route::get('/', [MfaChallengeController::class, 'show'])->name('mfa');
            Route::post('/', [MfaChallengeController::class, 'verify'])->name('mfa.verify');
            Route::post('/passkey/options', [MfaChallengeController::class, 'passkeyOptions'])->name('mfa.passkey.options');
            Route::post('/passkey', [MfaChallengeController::class, 'verifyPasskey'])->name('mfa.passkey');

            Route::middleware(EnsureOperatorMfa::class)->prefix('step-up')->name('step-up.')->group(static function (): void {
                Route::post('/passkey/options', [StepUpPasskeyController::class, 'options'])->name('passkey.options');
                Route::post('/passkey', [StepUpPasskeyController::class, 'confirm'])->name('passkey');
            });
        });
};

$domain = ConsolePanelProvider::domain();

$domain === null ? $routes() : Route::domain($domain)->group($routes);
