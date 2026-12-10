<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use LaravelAwsOps\Contracts\PasskeyVerifier;

/**
 * A host's PasskeyVerifier for tests: every operator has a passkey when
 * $registered, and every assertion verifies when $verifies. $calls records
 * each issue() as [purpose] and each verify() as [purpose, payload].
 */
final class FakePasskeyVerifier implements PasskeyVerifier
{
    /** @var list<array{0: string, 1?: array<string, mixed>}> */
    public array $calls = [];

    public function __construct(
        private readonly bool $registered,
        private readonly bool $verifies = false,
    ) {}

    public function isRegisteredFor(Authenticatable $operator): bool
    {
        return $this->registered;
    }

    public function issue(Authenticatable $operator, string $purpose): array
    {
        $this->calls[] = [$purpose];

        return ['challenge' => 'test'];
    }

    public function verify(Authenticatable $operator, string $purpose, array $payload): bool
    {
        $this->calls[] = [$purpose, $payload];

        return $this->verifies;
    }

    /**
     * The purposes asked for, in order.
     *
     * @return list<string>
     */
    public function purposes(): array
    {
        return array_map(static fn (array $call): string => $call[0], $this->calls);
    }
}
