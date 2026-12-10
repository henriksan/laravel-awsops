<?php

declare(strict_types=1);

namespace LaravelAwsOps\Queues;

final readonly class QueueDepth
{
    /**
     * @param  string  $service  the queue group's key in ops.aws.apps.<id>.queues
     */
    public function __construct(
        public string $service,
        public string $label,
        public string $queue,
        public int $pending,
        public int $delayed,
        public int $reserved,
    ) {}
}
