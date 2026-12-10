<?php

declare(strict_types=1);

use LaravelAwsOps\Redis\ReadOnlyRedis;
use LaravelAwsOps\Redis\ReadOnlyViolation;
use LaravelAwsOps\Tests\Support\FakeRedisConnection;
use LaravelAwsOps\Tests\Support\PackageFiles;

it('offers INFO, LLEN, ZCARD and DBSIZE and nothing else', function (): void {
    $methods = collect((new ReflectionClass(ReadOnlyRedis::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn (ReflectionMethod $method): string => $method->getName())
        ->sort()
        ->values()
        ->all();

    expect($methods)->toBe(['__construct', 'bindingFor', 'dbsize', 'forConnection', 'fromConfig', 'info', 'llen', 'zcard'])
        ->and(ReadOnlyRedis::AllowedCommands)->toBe(['INFO', 'LLEN', 'ZCARD', 'DBSIZE'])
        ->and((new ReflectionClass(ReadOnlyRedis::class))->isFinal())->toBeTrue()
        ->and(method_exists(ReadOnlyRedis::class, '__call'))->toBeFalse();
});

it('sends only the allowed commands to Redis', function (): void {
    $connection = new FakeRedisConnection(['llen q' => 4, 'zcard q:delayed' => 2, 'dbsize' => 99, 'info memory' => ['used_memory' => 10]]);
    $redis = new ReadOnlyRedis($connection);

    expect($redis->llen('q'))->toBe(4)
        ->and($redis->zcard('q:delayed'))->toBe(2)
        ->and($redis->dbsize())->toBe(99)
        ->and($redis->info('memory'))->toBe(['used_memory' => 10])
        ->and(array_column($connection->sent, 0))->toBe(['llen', 'zcard', 'dbsize', 'info']);
});

it('refuses every other command, even from inside the class', function (string $command): void {
    $connection = new FakeRedisConnection([]);
    $run = (new ReflectionMethod(ReadOnlyRedis::class, 'run'))->getClosure(new ReadOnlyRedis($connection));

    expect(fn () => $run($command, ['x']))->toThrow(ReadOnlyViolation::class, "Redis {$command} is not allowed in laravel-awsops.")
        ->and(fn () => $run($command, ['x']))->toThrow(LogicException::class)
        ->and($connection->sent)->toBe([]);
})->with(['KEYS', 'GET', 'SCAN', 'SET', 'DEL', 'FLUSHALL', 'FLUSHDB', 'CONFIG', 'EVAL', 'CLIENT', 'HGETALL', 'LRANGE', 'info', 'llen']);

it('refuses an INFO section that is not a plain word', function (string $section): void {
    $connection = new FakeRedisConnection([]);

    expect(fn () => (new ReadOnlyRedis($connection))->info($section))->toThrow(ReadOnlyViolation::class, 'Not an INFO section.')
        ->and($connection->sent)->toBe([]);
})->with(["memory\r\nFLUSHALL", 'all everything', '']);

it('flattens the nested INFO reply of Predis', function (): void {
    $redis = new ReadOnlyRedis(new FakeRedisConnection(['info memory' => ['Memory' => ['used_memory' => 5, 'maxmemory' => 10]]]));

    expect($redis->info('memory'))->toBe(['used_memory' => 5, 'maxmemory' => 10]);
});

it('is the only package code that talks to Redis', function (): void {
    $files = array_values(array_filter(
        PackageFiles::phpFiles(['src']),
        fn (string $file): bool => ! str_ends_with($file, '/src/Redis/ReadOnlyRedis.php'),
    ));

    expect($files)->toContain(PackageFiles::path('src/Queues/QueueDepths.php'))
        ->and(PackageFiles::matching($files, '/Facades\\\\Redis\b|\bRedis::|app\(\s*[\'"]redis|RedisManager|Predis|new\s+\\\\?Redis\b/'))->toBe([]);
});

it('reads the app connection\'s server without any key prefix', function (): void {
    $managerConfig = (new ReflectionMethod(ReadOnlyRedis::class, 'managerConfig'))->getClosure();

    $config = $managerConfig([
        'client' => 'phpredis',
        'options' => ['cluster' => 'redis', 'prefix' => 'platform_database_'],
        'default' => ['host' => 'valkey.internal', 'port' => '6379', 'scheme' => 'tls', 'prefix' => 'x_'],
    ], 'default');

    expect($config)->toBe([
        'options' => ['cluster' => 'redis', 'prefix' => ''],
        'awsops' => ['host' => 'valkey.internal', 'port' => '6379', 'scheme' => 'tls', 'prefix' => ''],
    ]);
});

it('connects on first use only', function (): void {
    $connects = 0;
    $redis = new ReadOnlyRedis(function () use (&$connects): FakeRedisConnection {
        $connects++;

        return new FakeRedisConnection(['dbsize' => 1]);
    });

    expect($connects)->toBe(0);

    $redis->dbsize();
    $redis->dbsize();

    expect($connects)->toBe(1);
});
