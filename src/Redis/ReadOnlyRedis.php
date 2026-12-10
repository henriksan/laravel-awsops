<?php

declare(strict_types=1);

namespace LaravelAwsOps\Redis;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\RedisManager;

/**
 * The package's only way into an app's Redis: INFO, LLEN, ZCARD and DBSIZE,
 * nothing else. Sessions and locks may live there, so KEYS, GET, SCAN and
 * every write are out of reach by construction: no other method exists and
 * run() refuses any other command.
 *
 * Its own connection has no key prefix, so keys are named in full, without
 * the connection's prefix.
 */
final class ReadOnlyRedis
{
    /** @var list<string> */
    public const array AllowedCommands = ['INFO', 'LLEN', 'ZCARD', 'DBSIZE'];

    /**
     * @param  Connection|Closure(): Connection  $connection  a closure connects on first use
     */
    public function __construct(private Connection|Closure $connection) {}

    /**
     * A connection to the server of an app Redis connection, without its key
     * prefix. It connects on the first command, so an unreachable or
     * unconfigured server is a read failure the console shows, not a crash
     * while building it.
     */
    public static function fromConfig(Application $app, string $connection): self
    {
        $redis = (array) config('database.redis');

        return new self(fn (): Connection => (new RedisManager(
            $app,
            (string) ($redis['client'] ?? 'phpredis'),
            self::managerConfig($redis, $connection),
        ))->connection('awsops'));
    }

    /**
     * The instance for an app Redis connection, one per connection.
     */
    public static function forConnection(string $connection): self
    {
        $binding = self::bindingFor($connection);

        if (! app()->bound($binding)) {
            app()->singleton($binding, fn (Application $app): self => self::fromConfig($app, $connection));
        }

        /** @var self */
        return app($binding);
    }

    /** The container key of forConnection()'s instance. */
    public static function bindingFor(string $connection): string
    {
        return self::class.':'.$connection;
    }

    /**
     * @param  array<mixed>  $redis  config('database.redis')
     * @return array<string, mixed>
     */
    private static function managerConfig(array $redis, string $connection): array
    {
        return [
            'options' => array_merge((array) ($redis['options'] ?? []), ['prefix' => '']),
            'awsops' => array_merge((array) ($redis[$connection] ?? []), ['prefix' => '']),
        ];
    }

    /**
     * @return array<string, mixed> one INFO section, flattened
     */
    public function info(string $section): array
    {
        if (preg_match('/^[a-z]+$/', $section) !== 1) {
            throw new ReadOnlyViolation('Not an INFO section.');
        }

        $info = $this->run('INFO', [$section]);

        if (! is_array($info)) {
            return [];
        }

        $flat = [];

        foreach ($info as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $innerKey => $innerValue) {
                    $flat[(string) $innerKey] = $innerValue;
                }
            } else {
                $flat[(string) $key] = $value;
            }
        }

        return $flat;
    }

    public function llen(string $key): int
    {
        return (int) $this->run('LLEN', [$key]);
    }

    public function zcard(string $key): int
    {
        return (int) $this->run('ZCARD', [$key]);
    }

    public function dbsize(): int
    {
        return (int) $this->run('DBSIZE');
    }

    /**
     * @param  list<string>  $parameters
     */
    private function run(string $command, array $parameters = []): mixed
    {
        if (! in_array($command, self::AllowedCommands, true)) {
            throw new ReadOnlyViolation("Redis {$command} is not allowed in laravel-awsops.");
        }

        if ($this->connection instanceof Closure) {
            $this->connection = ($this->connection)();
        }

        return $this->connection->command(strtolower($command), $parameters);
    }
}
