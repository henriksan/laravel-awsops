<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use Carbon\CarbonImmutable;
use LogicException;
use SensitiveParameter;

/**
 * One version of a hosting app's settings secret, as read. The value never
 * shows in a dump, a stack trace or a serialized payload: it is a sensitive
 * parameter, __debugInfo leaves it out and __serialize refuses.
 */
final readonly class SecretValue
{
    public function __construct(
        public ?string $versionId,
        public ?CarbonImmutable $createdAt,
        #[SensitiveParameter]
        public string $secretString,
    ) {}

    /**
     * @return array{versionId: ?string, createdAt: ?string, secretString: string}
     */
    public function __debugInfo(): array
    {
        return [
            'versionId' => $this->versionId,
            'createdAt' => $this->createdAt?->toIso8601String(),
            'secretString' => '[hidden]',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A secret value is never serialized.');
    }
}
