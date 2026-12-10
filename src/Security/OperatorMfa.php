<?php

declare(strict_types=1);

namespace LaravelAwsOps\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use LaravelAwsOps\Contracts\Operators;

/**
 * The console's second-factor gate. The host's sign-in may ask for no second
 * factor, so the console asks for one once per session and again after
 * ops.console.mfa.session_minutes: a TOTP code (Operators) or a passkey
 * (PasskeyVerifier, when the host binds one).
 */
final class OperatorMfa
{
    public const string SessionKey = 'ops.mfa';

    public const int DefaultSessionMinutes = 480;

    public function __construct(
        private readonly Session $session,
        private readonly Operators $operators,
        private readonly Passkeys $passkeys,
    ) {}

    /** Whether the operator has a second factor the console can ask for. */
    public function isEnrolled(?Authenticatable $operator): bool
    {
        return $operator !== null
            && ($this->operators->hasTotp($operator) || $this->passkeys->offeredTo($operator));
    }

    public function markVerified(Authenticatable $operator): void
    {
        $this->session->put(self::SessionKey, [
            'user_id' => $operator->getAuthIdentifier(),
            'at' => now()->getTimestamp(),
        ]);
    }

    public function isVerified(?Authenticatable $operator): bool
    {
        if ($operator === null || ! $this->isEnrolled($operator)) {
            return false;
        }

        $state = $this->session->get(self::SessionKey);

        if (! is_array($state)
            || ! array_key_exists('user_id', $state)
            || $state['user_id'] !== $operator->getAuthIdentifier()
            || ! is_int($state['at'] ?? null)) {
            return false;
        }

        $age = now()->getTimestamp() - $state['at'];

        return $age >= 0 && $age <= 60 * self::lifetimeMinutes();
    }

    /** ops.console.mfa.session_minutes when it is an integer of at least 1, else 480. */
    public static function lifetimeMinutes(): int
    {
        $minutes = config('ops.console.mfa.session_minutes');

        return is_int($minutes) && $minutes >= 1 ? $minutes : self::DefaultSessionMinutes;
    }
}
