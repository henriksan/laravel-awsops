<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use Illuminate\Redis\Connections\Connection;
use RuntimeException;

/**
 * A Redis connection that answers from a map ("llen rho_database_queues:default"
 * => 3) and records every command it is sent. With no map it behaves like
 * an unreachable server.
 */
final class FakeRedisConnection extends Connection
{
    /** @var list<array{0: string, 1: array<int, mixed>}> */
    public array $sent = [];

    /**
     * @param  array<string, mixed>|null  $replies  null: every command fails
     */
    public function __construct(private readonly ?array $replies = null) {}

    public function command($method, array $parameters = []): mixed
    {
        $this->sent[] = [$method, $parameters];

        if ($this->replies === null) {
            throw new RuntimeException('Connection refused');
        }

        return $this->replies[trim($method.' '.implode(' ', $parameters))] ?? 0;
    }

    public function createSubscription($channels, Closure $callback, $method = 'subscribe'): void {}
}
