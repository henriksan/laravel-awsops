<?php

declare(strict_types=1);

use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Exceptions\UnknownAwsApp;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;

it('reads the defaults', function (): void {
    expect($this->freshOpsConfig()['aws'])->toBe(['region' => 'us-east-1', 'hosting_app' => null, 'apps' => []]);

    $apps = AwsApps::fromConfig(config());

    expect($apps->region())->toBe('us-east-1')
        ->and($apps->ids())->toBe([])
        ->and($apps->all())->toBe([]);
});

it('reads the region from OPS_AWS_REGION', function (): void {
    $this->setOpsEnv('OPS_AWS_REGION', 'eu-north-1');
    expect($this->freshOpsConfig()['aws']['region'])->toBe('eu-north-1');

    $this->setOpsEnv('OPS_AWS_REGION', '');
    expect($this->freshOpsConfig()['aws']['region'])->toBe('us-east-1');
});

it('fills an app\'s defaults', function (): void {
    $app = (new AwsApps(['region' => 'eu-central-1', 'apps' => ['solo' => [
        'cluster' => ' solo ',
        'role_arn' => '',
        'aurora_cluster' => '',
        'services' => ['web' => ['service' => 'solo-web', 'container' => 'web', 'log_group' => '']],
        'queues' => ['jobs' => []],
        'redis_groups' => ['cache' => ['replication_group' => 'solo-redis']],
    ]]]))->get('solo');

    expect($app->id)->toBe('solo')
        ->and($app->region)->toBe('eu-central-1')
        ->and($app->roleArn)->toBeNull()
        ->and($app->cluster)->toBe('solo')
        ->and($app->auroraCluster)->toBeNull()
        ->and($app->services)->toBe(['web' => [
            'label' => 'web', 'service' => 'solo-web', 'container' => 'web', 'log_group' => null, 'stream_prefix' => null,
        ]])
        ->and($app->queues)->toBe(['jobs' => [
            'label' => 'jobs', 'redis_connection' => 'default', 'redis_prefix' => '', 'queues' => ['default'],
        ]])
        ->and($app->redisGroups)->toBe(['cache' => [
            'label' => 'cache', 'replication_group' => 'solo-redis', 'redis_connection' => 'default', 'memory_warning_percent' => 75,
        ]])
        ->and($app->alarmPrefixes)->toBe([])
        ->and($app->costTags)->toBe([]);
});

it('reads two apps', function (): void {
    $apps = new AwsApps(AwsAppsFixture::twoApps());
    $platform = $apps->get('platform');
    $shop = $apps->get('shop');

    expect($apps->ids())->toBe(['platform', 'shop'])
        ->and($platform->region)->toBe('eu-central-1')
        ->and($shop->region)->toBe('eu-central-1')
        ->and($platform->roleArn)->toBeNull()
        ->and($platform->cluster)->toBe('rhoaws')
        ->and($platform->services['platform-ops'])->toBe([
            'label' => 'Platform ops',
            'service' => 'rhoaws-platform-ops',
            'container' => 'platform',
            'log_group' => '/ecs/rhoaws-platform',
            'stream_prefix' => 'ops/',
        ])
        ->and($platform->queues['platform']['redis_connection'])->toBe('queue')
        ->and($platform->auroraCluster)->toBe('rhoaws-aurora')
        ->and($platform->alarmPrefixes)->toBe(['rhoaws-ops-'])
        ->and($shop->roleArn)->toBe('arn:aws:iam::111111111111:role/shop-ops-read')
        ->and($shop->services['worker']['log_group'])->toBeNull()
        ->and($shop->queues['web']['queues'])->toBe(['default', 'emails'])
        ->and($shop->redisGroups['cache']['memory_warning_percent'])->toBe(80)
        ->and($shop->alarmPrefixes)->toBe(['shop-ops-', 'shop-db-'])
        ->and($shop->costTags)->toBe(['Project' => ['shop']]);
});

it('refuses an unknown app', function (): void {
    $apps = new AwsApps(AwsAppsFixture::twoApps());

    expect($apps->has('billing'))->toBeFalse()
        ->and(fn () => $apps->get('billing'))->toThrow(UnknownAwsApp::class, '"billing"');

    try {
        $apps->get('Bad App!');
        $this->fail('Expected UnknownAwsApp.');
    } catch (UnknownAwsApp $e) {
        expect($e->getMessage())->not->toContain('Bad App!');
    }

    expect(fn () => AwsApps::fromConfig(config())->get('platform'))->toThrow(UnknownAwsApp::class);
});

it('refuses malformed configuration', function (array $aws, string $path, ?string $secret = null): void {
    try {
        new AwsApps($aws);
        $this->fail('Expected InvalidArgumentException.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain($path);

        if ($secret !== null) {
            expect($e->getMessage())->not->toContain($secret);
        }
    }
})->with([
    'upper-case app id' => [['apps' => ['Shop' => []]], 'ops.aws.apps'],
    'app id with a space' => [['apps' => ['a b' => []]], 'ops.aws.apps'],
    'app id of 41 characters' => [['apps' => [str_repeat('a', 41) => []]], 'ops.aws.apps'],
    'unknown region' => [['region' => 'moon-1'], 'ops.aws.region'],
    'apps as a string' => [['apps' => 'shop'], 'ops.aws.apps'],
    'app not an array' => [['apps' => ['shop' => 'x']], 'ops.aws.apps.shop'],
    'role ARN not an ARN' => [['apps' => ['shop' => ['role_arn' => 'not-an-arn']]], 'ops.aws.apps.shop.role_arn', 'not-an-arn'],
    'role ARN of a user' => [['apps' => ['shop' => ['role_arn' => 'arn:aws:iam::123456789012:user/ops']]], 'ops.aws.apps.shop.role_arn'],
    'service without service' => [['apps' => ['shop' => ['services' => ['web' => ['container' => 'web']]]]], 'ops.aws.apps.shop.services.web.service'],
    'service without container' => [['apps' => ['shop' => ['services' => ['web' => ['service' => 'shop-web']]]]], 'ops.aws.apps.shop.services.web.container'],
    'redis group without replication group' => [['apps' => ['shop' => ['redis_groups' => ['cache' => []]]]], 'ops.aws.apps.shop.redis_groups.cache.replication_group'],
    'memory warning at 0' => [['apps' => ['shop' => ['redis_groups' => ['cache' => ['replication_group' => 'r', 'memory_warning_percent' => 0]]]]], 'ops.aws.apps.shop.redis_groups.cache.memory_warning_percent'],
    'memory warning at 101' => [['apps' => ['shop' => ['redis_groups' => ['cache' => ['replication_group' => 'r', 'memory_warning_percent' => 101]]]]], 'ops.aws.apps.shop.redis_groups.cache.memory_warning_percent'],
    'alarm prefixes as a string' => [['apps' => ['shop' => ['alarm_prefixes' => 'shop-ops-']]], 'ops.aws.apps.shop.alarm_prefixes'],
    'empty queue name' => [['apps' => ['shop' => ['queues' => ['web' => ['queues' => ['default', '']]]]]], 'ops.aws.apps.shop.queues.web.queues'],
    'cost tag values not a list' => [['apps' => ['shop' => ['cost_filters' => ['tags' => ['Project' => 'shop']]]]], 'ops.aws.apps.shop.cost_filters.tags'],
]);

it('accepts a role ARN in another partition and with a path', function (): void {
    $arn = 'arn:aws-us-gov:iam::123456789012:role/ops/read-only';

    expect((new AwsApps(['apps' => ['shop' => ['role_arn' => $arn]]]))->get('shop')->roleArn)->toBe($arn);
});

it('reads the node health settings and the self service', function (): void {
    $app = (new AwsApps(['apps' => ['solo' => [
        'services' => ['web' => ['service' => 'solo-web', 'container' => 'web']],
        'self_service' => ' web ',
        'node_health' => ['log_group' => ' /custom/perf ', 'load_balancer' => 'app/solo/abc'],
    ]]]))->get('solo');

    expect($app->selfService)->toBe('web')
        ->and($app->nodeHealthLogGroup)->toBe('/custom/perf')
        ->and($app->loadBalancer)->toBe('app/solo/abc');
});

it('leaves them unset when absent, empty or null', function (array $config): void {
    $app = (new AwsApps(['apps' => ['solo' => $config]]))->get('solo');

    expect($app->selfService)->toBeNull()
        ->and($app->nodeHealthLogGroup)->toBeNull()
        ->and($app->loadBalancer)->toBeNull();
})->with([
    'node health absent' => [[]],
    'node health null' => [['node_health' => null]],
    'node health values empty' => [['node_health' => ['log_group' => '', 'load_balancer' => '']]],
    'self service empty' => [['self_service' => '']],
]);

it('marks the platform fixture\'s ops service as itself', function (): void {
    $apps = new AwsApps(AwsAppsFixture::twoApps());

    expect($apps->get('platform')->selfService)->toBe('platform-ops')
        ->and($apps->get('shop')->selfService)->toBeNull()
        ->and($apps->get('platform')->loadBalancer)->toBeNull()
        ->and($apps->get('shop')->loadBalancer)->toBeNull();
});

it('refuses malformed node health and self service', function (array $config, string $path, ?string $secret = null): void {
    try {
        new AwsApps(['apps' => ['solo' => $config]]);
        $this->fail('Expected InvalidArgumentException.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain($path);

        if ($secret !== null) {
            expect($e->getMessage())->not->toContain($secret);
        }
    }
})->with([
    'self service not a service' => [['services' => ['web' => ['service' => 'solo-web', 'container' => 'web']], 'self_service' => 'nope'], 'ops.aws.apps.solo.self_service', 'nope'],
    'node health a string' => [['node_health' => 'x'], 'ops.aws.apps.solo.node_health'],
    'load balancer not a string' => [['node_health' => ['load_balancer' => 5]], 'ops.aws.apps.solo.node_health.load_balancer'],
]);
