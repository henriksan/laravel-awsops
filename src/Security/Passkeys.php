<?php

declare(strict_types=1);

namespace LaravelAwsOps\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use LaravelAwsOps\Contracts\PasskeyVerifier;

/**
 * Decides whether passkey step-up is offered. It is offered only when the
 * host binds a PasskeyVerifier and the operator has a registered passkey.
 */
final class Passkeys
{
    public function __construct(private readonly Container $container) {}

    public function verifier(): ?PasskeyVerifier
    {
        if (! $this->container->bound(PasskeyVerifier::class)) {
            return null;
        }

        $verifier = $this->container->make(PasskeyVerifier::class);

        // The host may bind anything here, so keep the runtime guard.
        // @phpstan-ignore instanceof.alwaysTrue
        return $verifier instanceof PasskeyVerifier ? $verifier : null;
    }

    public function offeredTo(?Authenticatable $operator): bool
    {
        return $operator !== null
            && ($verifier = $this->verifier()) !== null
            && $verifier->isRegisteredFor($operator);
    }
}
