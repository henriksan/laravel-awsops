<?php

declare(strict_types=1);

use Aws\Exception\AwsException;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsClientFactory;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use PHPUnit\Framework\ExpectationFailedException;

it('fakes AWS in every test by default', function (): void {
    $this->useTwoAwsApps();

    expect(fn () => app(AwsResolver::class)->forApp('platform')->ecs()->listClusters())
        ->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('Mock queue is empty')->toContain('ListClusters');
        });
});

it('fakes AWS again after a reboot', function (): void {
    $this->rebootWith(agent: true);
    $this->useTwoAwsApps();

    expect(fn () => app(AwsResolver::class)->forApp('platform')->ecs()->listClusters())
        ->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('Mock queue is empty')->toContain('ListClusters');
        });
});

it('replies in call order and checks each command', function (): void {
    $this->useTwoAwsApps();
    $handler = $this->fakeAws(
        AwsFixtures::expect('ListClusters', ['clusterArns' => ['arn:a']], fn (array $args) => expect($args['maxResults'])->toBe(5)),
        AwsFixtures::expect('DescribeClusters', ['clusters' => []]),
    );
    $ecs = app(AwsResolver::class)->forApp('platform')->ecs();

    expect($ecs->listClusters(['maxResults' => 5])['clusterArns'])->toBe(['arn:a'])
        ->and($ecs->describeClusters()['clusters'])->toBe([])
        ->and($handler->count())->toBe(0);
});

it('fails a reply sent for the wrong command', function (): void {
    $this->useTwoAwsApps();
    $this->fakeAws(AwsFixtures::expect('DescribeClusters'));

    expect(fn () => app(AwsResolver::class)->forApp('platform')->ecs()->listClusters())
        ->toThrow(ExpectationFailedException::class);
});

it('carries denied and error codes, and never retries', function (): void {
    $this->useTwoAwsApps();
    $this->fakeAws(AwsFixtures::denied('ListClusters'), AwsFixtures::error('ListClusters', 'ThrottlingException', 400));
    $ecs = app(AwsResolver::class)->forApp('platform')->ecs();

    expect(fn () => $ecs->listClusters())->toThrow(function (AwsException $e): void {
        expect($e->getAwsErrorCode())->toBe('AccessDeniedException')
            ->and($e->getStatusCode())->toBe(403);
    });

    expect(fn () => $ecs->listClusters())->toThrow(function (AwsException $e): void {
        expect($e->getAwsErrorCode())->toBe('ThrottlingException')
            ->and($e->getStatusCode())->toBe(400);
    });
});

it('routes replies by command name, as often as asked', function (): void {
    $this->useTwoAwsApps();
    $router = $this->routeAws([
        'ListClusters' => ['clusterArns' => []],
        'DescribeClusters' => fn (array $args): array => ['clusters' => [['clusterName' => $args['clusters'][0]]]],
        'ListServices' => AwsFixtures::denied('ListServices'),
    ]);
    $ecs = app(AwsResolver::class)->forApp('platform')->ecs();

    $ecs->listClusters();
    $ecs->listClusters();

    expect($router->calls('ListClusters'))->toHaveCount(2)
        ->and($ecs->describeClusters(['clusters' => ['rhoaws']])['clusters'][0]['clusterName'])->toBe('rhoaws');

    foreach ($router->sent as $sent) {
        foreach (array_keys($sent['args']) as $key) {
            expect(str_starts_with($key, '@'))->toBeFalse();
        }
    }

    expect(fn () => $ecs->listServices())->toThrow(function (AwsException $e): void {
        expect($e->getAwsErrorCode())->toBe('AccessDeniedException');
    });

    expect(fn () => $ecs->listTasks())->toThrow(RuntimeException::class, 'No AWS route for ListTasks.');
});

it('builds a two-app configuration', function (): void {
    $this->useTwoAwsApps();
    $apps = app(AwsApps::class);

    expect($apps->ids())->toBe(['platform', 'shop']);

    $platform = $apps->get('platform');
    $shop = $apps->get('shop');

    $facets = static fn ($app): array => [
        'cluster' => [$app->cluster],
        'service' => array_column($app->services, 'service'),
        'log group' => array_values(array_filter(array_column($app->services, 'log_group'))),
        'queue connection' => array_column($app->queues, 'redis_connection'),
        'replication group' => array_column($app->redisGroups, 'replication_group'),
        'aurora' => [$app->auroraCluster],
        'alarm prefix' => $app->alarmPrefixes,
    ];

    $a = $facets($platform);
    $b = $facets($shop);

    foreach ($a as $facet => $values) {
        expect($values)->not->toBe([], "platform has no {$facet}")
            ->and($b[$facet])->not->toBe([], "shop has no {$facet}")
            ->and(array_intersect($values, $b[$facet]))->toBe([], "the apps share a {$facet}");
    }

    expect($platform->roleArn)->toBeNull()
        ->and($shop->roleArn)->not->toBeNull();
});

it('re-reads the configuration after useAwsConfig', function (): void {
    expect(app(AwsApps::class)->ids())->toBe([]);

    $this->useAwsConfig(['region' => 'eu-west-1', 'apps' => ['solo' => ['cluster' => 'solo']]]);

    expect(app(AwsApps::class)->ids())->toBe(['solo'])
        ->and(app(AwsApps::class)->region())->toBe('eu-west-1');

    $solo = app(AwsApps::class)->get('solo');

    expect(fn () => app(AwsClientFactory::class)->forApp($solo)->ecs()->listClusters())
        ->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('Mock queue is empty');
        });
});
