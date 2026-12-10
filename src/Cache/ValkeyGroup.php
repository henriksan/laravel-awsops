<?php

declare(strict_types=1);

namespace LaravelAwsOps\Cache;

final readonly class ValkeyGroup
{
    /**
     * @param  list<array{id: string, role: ?string, az: ?string}>  $nodes  primary first
     */
    public function __construct(
        public string $identifier,
        public string $status,
        public ?string $engine,
        public ?string $nodeType,
        public bool $automaticFailover,
        public bool $multiAz,
        public array $nodes,
    ) {}

    public function primaryNode(): ?string
    {
        return $this->nodes[0]['id'] ?? null;
    }

    public function firstReplica(): ?string
    {
        foreach ($this->nodes as $node) {
            if ($node['role'] === 'replica') {
                return $node['id'];
            }
        }

        return null;
    }
}
