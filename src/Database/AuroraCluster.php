<?php

declare(strict_types=1);

namespace LaravelAwsOps\Database;

final readonly class AuroraCluster
{
    /**
     * @param  list<AuroraInstance>  $instances
     */
    public function __construct(
        public string $identifier,
        public string $status,
        public string $engine,
        public string $engineVersion,
        public ?float $minAcu,
        public ?float $maxAcu,
        public bool $multiAz,
        public array $instances,
    ) {}

    public function reader(): ?AuroraInstance
    {
        foreach ($this->instances as $instance) {
            if (! $instance->isWriter) {
                return $instance;
            }
        }

        return null;
    }
}
