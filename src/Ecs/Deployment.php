<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

final readonly class Deployment
{
    public function __construct(
        public string $status,
        public ?string $revision,
        public ?string $rolloutState,
        public int $desired,
        public int $running,
        public int $pending,
        public int $failedTasks,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $updatedAt,
    ) {}
}
