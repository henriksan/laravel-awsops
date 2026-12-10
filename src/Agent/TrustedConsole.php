<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

/**
 * One console key this agent trusts, with the scopes it was granted. A
 * paired key ($paired) is granted every scope, so the agent's cap decides;
 * $replaces names the key it succeeds during a console key rotation.
 */
final readonly class TrustedConsole
{
    /**
     * @param  string  $publicKey  raw 32 bytes
     * @param  list<Scope>  $granted
     */
    public function __construct(
        public string $keyId,
        public string $publicKey,
        public array $granted,
        public bool $paired = false,
        public ?string $replaces = null,
    ) {}

    /**
     * The granted scopes the agent's cap also lists.
     *
     * @param  list<Scope>  $cap
     * @return list<Scope>
     */
    public function effectiveScopes(array $cap): array
    {
        return array_values(array_filter(
            $this->granted,
            static fn (Scope $scope): bool => in_array($scope, $cap, true),
        ));
    }
}
