<?php

declare(strict_types=1);

namespace LaravelAwsOps\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optional WebAuthn step-up. The package binds no implementation: with no
 * binding, passkey step-up is not offered and TOTP is used instead.
 */
interface PasskeyVerifier
{
    /** True when the operator has at least one registered passkey. */
    public function isRegisteredFor(Authenticatable $operator): bool;

    /**
     * WebAuthn request options for the browser, challenge kept server-side for $purpose.
     *
     * @return array<array-key, mixed>
     */
    public function issue(Authenticatable $operator, string $purpose): array;

    /**
     * Checks the assertion against the pending challenge for $purpose; the challenge is spent whatever the outcome.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verify(Authenticatable $operator, string $purpose, array $payload): bool;
}
