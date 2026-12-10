<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

final readonly class ServiceStatus
{
    /**
     * @param  list<Deployment>  $deployments
     * @param  list<TaskStatus>  $tasks
     * @param  list<array{at: ?CarbonImmutable, message: string}>  $events  newest first, at most EcsInventory::EventLimit
     * @param  string|null  $targetGroup  its first ALB target group's ARN suffix (targetgroup/name/id), the CloudWatch TargetGroup dimension
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $name,
        public string $status,
        public int $desired,
        public int $running,
        public int $pending,
        public array $deployments,
        public array $tasks,
        public array $events,
        public ?string $targetGroup = null,
    ) {}

    public function primaryDeployment(): ?Deployment
    {
        foreach ($this->deployments as $deployment) {
            if ($deployment->status === 'PRIMARY') {
                return $deployment;
            }
        }

        return null;
    }

    public function isMissing(): bool
    {
        return $this->status === 'MISSING';
    }
}
