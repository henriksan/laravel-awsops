<?php

declare(strict_types=1);

namespace LaravelAwsOps\Database;

final readonly class AuroraInstance
{
    public function __construct(
        public string $identifier,
        public bool $isWriter,
        public ?string $status,
        public ?string $instanceClass,
        public ?string $availabilityZone,
    ) {}
}
