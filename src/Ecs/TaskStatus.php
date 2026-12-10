<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

final readonly class TaskStatus
{
    public function __construct(
        public string $id,
        public string $arn,
        public string $lastStatus,
        public string $desiredStatus,
        public string $healthStatus,
        public ?string $revision,
        public ?string $imageDigest,
        public ?string $image,
        public ?string $availabilityZone,
        public ?string $privateIp,
        public ?CarbonImmutable $startedAt,
        public bool $execEnabled,
        public ?string $cpu = null,
        public ?string $memory = null,
    ) {}

    /**
     * The task size, "1 vCPU / 2 GB" (cpu in CPU units, 1024 a vCPU;
     * memory in MiB); null when DescribeTasks gave none.
     */
    public function size(): ?string
    {
        if (! is_numeric($this->cpu) || ! is_numeric($this->memory)) {
            return null;
        }

        $vcpu = rtrim(rtrim(number_format((float) $this->cpu / 1024, 2, '.', ''), '0'), '.');
        $memory = (float) $this->memory >= 1024
            ? rtrim(rtrim(number_format((float) $this->memory / 1024, 1, '.', ''), '0'), '.').' GB'
            : ((int) $this->memory).' MB';

        return "{$vcpu} vCPU / {$memory}";
    }

    public function isHealthy(): bool
    {
        return $this->healthStatus === 'HEALTHY';
    }
}
