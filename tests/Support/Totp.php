<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TotpProviderContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use LaravelAwsOps\Tests\Fixtures\User;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP helpers for tests, backed by Laravel Fortify and Google2FA.
 */
final class Totp
{
    public static function useFortify(): void
    {
        app()->instance(
            TotpProviderContract::class,
            new TwoFactorAuthenticationProvider(app(Google2FA::class), app('cache.store')),
        );
    }

    /**
     * A user with a confirmed TOTP secret. Without $plainSecret a fresh one is generated.
     *
     * @return array{0: User, 1: string}
     */
    public static function confirmedUser(string $email = 'ops@example.test', ?string $plainSecret = null): array
    {
        $secret = $plainSecret ?? app(Google2FA::class)->generateSecretKey();

        $user = User::query()->create([
            'name' => 'Ada Operator',
            'email' => $email,
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);

        return [$user, $secret];
    }

    public static function currentCode(string $secret): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }
}
