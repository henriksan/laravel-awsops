<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Carbon\CarbonImmutable;

/**
 * A one-time pairing code as shown to the operator once, never stored.
 */
final readonly class IssuedPairingCode
{
    /**
     * @param  string  $code  formatted as XXXXX-XXXXX
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $code,
        public CarbonImmutable $expiresAt,
    ) {}

    /**
     * @return array{expiresAt: string}
     */
    public function __debugInfo(): array
    {
        return ['expiresAt' => $this->expiresAt->toIso8601String()];
    }
}
