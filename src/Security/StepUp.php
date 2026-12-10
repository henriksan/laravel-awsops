<?php

declare(strict_types=1);

namespace LaravelAwsOps\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Contracts\Operators;

/**
 * Re-confirmation before a write: a TOTP code or a passkey from the last
 * five minutes, by the same operator, in this session. A password or a
 * recovery code never counts. Writes call ensure() first.
 */
final class StepUp
{
    public const int MaxAgeSeconds = 300;

    public const string SessionKey = 'ops.stepped_up_at';

    public const string MethodTotp = 'totp';

    public const string MethodPasskey = 'passkey';

    /** The PasskeyVerifier purpose of a step-up; never the MFA challenge's. */
    public const string PasskeyPurpose = 'ops-step-up';

    public function __construct(
        private readonly Session $session,
        private readonly Operators $operators,
        private readonly Passkeys $passkeys,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Checks the TOTP code and, when it is right, starts a fresh step-up
     * window. Both outcomes are audited.
     */
    public function confirm(Authenticatable $operator, #[\SensitiveParameter] string $code): bool
    {
        if (! $this->operators->verifyTotp($code, $operator)) {
            $this->audit->record(AuditAction::StepUpFailed, status: AuditStatus::Refused, operator: $operator, stepUpMethod: self::MethodTotp);

            return false;
        }

        $this->record($operator, self::MethodTotp);
        $this->audit->record(AuditAction::StepUpConfirmed, operator: $operator, stepUpMethod: self::MethodTotp);

        return true;
    }

    /**
     * Checks a passkey assertion against the step-up challenge and, when it
     * verifies, starts a fresh step-up window. False when no verifier is
     * bound. Both outcomes are audited.
     *
     * @param  array<string, mixed>  $payload  the browser's credential
     */
    public function confirmWithPasskey(Authenticatable $operator, array $payload): bool
    {
        $verifier = $this->passkeys->verifier();

        if ($verifier === null || ! $verifier->verify($operator, self::PasskeyPurpose, $payload)) {
            $this->audit->record(AuditAction::StepUpFailed, status: AuditStatus::Refused, operator: $operator, stepUpMethod: self::MethodPasskey);

            return false;
        }

        $this->record($operator, self::MethodPasskey);
        $this->audit->record(AuditAction::StepUpConfirmed, operator: $operator, stepUpMethod: self::MethodPasskey);

        return true;
    }

    /**
     * A second factor the caller has already verified (the MFA challenge):
     * MethodTotp or MethodPasskey.
     */
    public function record(Authenticatable $operator, string $method = self::MethodTotp): void
    {
        $this->session->put(self::SessionKey, [
            'user_id' => $operator->getAuthIdentifier(),
            'at' => now()->getTimestamp(),
            'method' => $method,
        ]);
    }

    public function isFresh(?Authenticatable $operator): bool
    {
        if ($operator === null) {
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

        return $age >= 0 && $age <= self::MaxAgeSeconds;
    }

    /** How the fresh step-up was confirmed, for a write's audit row; null when not fresh. */
    public function method(?Authenticatable $operator): ?string
    {
        if (! $this->isFresh($operator)) {
            return null;
        }

        $state = $this->session->get(self::SessionKey);
        $method = is_array($state) ? ($state['method'] ?? null) : null;

        return is_string($method) ? $method : null;
    }

    /**
     * When the fresh step-up was confirmed (the session's unix seconds),
     * for the signed step-up claim; null when not fresh.
     */
    public function confirmedAt(?Authenticatable $operator): ?int
    {
        if (! $this->isFresh($operator)) {
            return null;
        }

        $state = $this->session->get(self::SessionKey);
        $at = is_array($state) ? ($state['at'] ?? null) : null;

        return is_int($at) ? $at : null;
    }

    /**
     * @throws StepUpRequired
     */
    public function ensure(?Authenticatable $operator): void
    {
        if (! $this->isFresh($operator)) {
            throw new StepUpRequired;
        }
    }

    public function forget(): void
    {
        $this->session->forget(self::SessionKey);
    }
}
