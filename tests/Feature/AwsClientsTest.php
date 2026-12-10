<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\MockHandler;
use Aws\Result;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsClientFactory;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Exceptions\UnknownAwsApp;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\AwsRouter;
use Psr\Http\Message\RequestInterface;

it('uses the SDK\'s default credentials when no role is configured', function (): void {
    $this->setOpsEnv('AWS_ACCESS_KEY_ID', 'AKIADEFAULTCHAIN0001');
    $this->setOpsEnv('AWS_SECRET_ACCESS_KEY', 'default-secret');

    $sent = [];
    $handler = new MockHandler([
        function (CommandInterface $c, RequestInterface $r) use (&$sent): Result {
            $sent[] = [$c->getName(), $r->getHeaderLine('Authorization')];

            return new Result(['clusterArns' => []]);
        },
    ]);

    $platform = (new AwsApps(AwsAppsFixture::twoApps()))->get('platform');
    (new AwsClientFactory($handler, retries: 0))->forApp($platform)->ecs()->listClusters();

    expect($sent)->toHaveCount(1)
        ->and($sent[0][0])->toBe('ListClusters')
        ->and($sent[0][1])->toContain('Credential=AKIADEFAULTCHAIN0001/')
        ->and($handler->count())->toBe(0);
});

it('assumes the configured role with the base credentials, then signs with the assumed ones', function (): void {
    $signed = [];
    $handler = new MockHandler([
        function (CommandInterface $c, RequestInterface $r): Result {
            expect($c->getName())->toBe('AssumeRole')
                ->and($c['RoleArn'])->toBe('arn:aws:iam::111111111111:role/shop-ops-read')
                ->and($c['RoleSessionName'])->toBe('laravel-awsops-shop')
                ->and($r->getHeaderLine('Authorization'))->toContain('Credential=AKIABASE000000000001/');

            return new Result(AwsFixtures::assumedRole());
        },
        function (CommandInterface $c, RequestInterface $r) use (&$signed): Result {
            $signed = [
                'name' => $c->getName(),
                'authorization' => $r->getHeaderLine('Authorization'),
                'token' => $r->getHeaderLine('X-Amz-Security-Token'),
            ];

            return new Result(['clusterArns' => []]);
        },
    ]);

    $shop = (new AwsApps(AwsAppsFixture::twoApps()))->get('shop');
    (new AwsClientFactory($handler, new Credentials('AKIABASE000000000001', 'base-secret'), retries: 0))
        ->forApp($shop)->ecs()->listClusters();

    expect($signed['name'])->toBe('ListClusters')
        ->and($signed['authorization'])->toContain('Credential=ASIAASSUMEDEXAMPLE01/')
        ->and($signed['token'])->toBe('assumed-token')
        ->and($handler->count())->toBe(0);
});

it('assumes the role once per app, shared by its clients', function (): void {
    $router = new AwsRouter([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'ListClusters' => ['clusterArns' => []],
        'DescribeAlarms' => ['MetricAlarms' => []],
    ]);
    $shop = (new AwsApps(AwsAppsFixture::twoApps()))->get('shop');
    $clients = (new AwsClientFactory($router, new Credentials('test', 'test'), retries: 0))->forApp($shop);

    $clients->ecs()->listClusters();
    $clients->ecs()->listClusters();
    $clients->cloudWatch()->describeAlarms();

    expect($router->calls('AssumeRole'))->toHaveCount(1)
        ->and($router->calls('ListClusters'))->toHaveCount(2)
        ->and($router->calls('DescribeAlarms'))->toHaveCount(1);
});

it('never calls STS for an app without a role', function (): void {
    $router = new AwsRouter([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'ListClusters' => ['clusterArns' => []],
        'DescribeAlarms' => ['MetricAlarms' => []],
    ]);
    $apps = new AwsApps(AwsAppsFixture::twoApps());
    $factory = new AwsClientFactory($router, new Credentials('test', 'test'), retries: 0);

    $factory->forApp($apps->get('platform'))->ecs()->listClusters();
    $factory->forApp($apps->get('platform'))->cloudWatch()->describeAlarms();

    expect($router->calls('AssumeRole'))->toBe([]);

    $factory->forApp($apps->get('shop'))->ecs()->listClusters();

    expect($router->calls('AssumeRole'))->toHaveCount(1)
        ->and($router->calls('AssumeRole')[0])->toMatchArray([
            'RoleArn' => 'arn:aws:iam::111111111111:role/shop-ops-read',
            'RoleSessionName' => 'laravel-awsops-shop',
        ]);
});

it('keeps one client per app and service', function (): void {
    $apps = new AwsApps(AwsAppsFixture::twoApps());
    $platform = $apps->get('platform');
    $shop = $apps->get('shop');
    $factory = new AwsClientFactory(new MockHandler, new Credentials('test', 'test'), retries: 0);

    $clients = $factory->forApp($platform);

    expect($factory->forApp($platform))->toBe($clients)
        ->and($clients->app)->toBe($platform)
        ->and($clients->ecs())->toBe($clients->ecs())
        ->and($clients->ecs())->not->toBe($clients->cloudWatch())
        ->and($clients->cloudWatch())->not->toBe($clients->cloudWatchLogs())
        ->and($clients->ecs())->not->toBe($factory->forApp($shop)->ecs())
        ->and($factory->forApp($platform))->not->toBe($factory->forApp($shop));
});

it('builds clients in the app\'s region and Cost Explorer in us-east-1', function (): void {
    $factory = new AwsClientFactory(new MockHandler, new Credentials('test', 'test'), retries: 0);
    $platform = $factory->forApp((new AwsApps(AwsAppsFixture::twoApps()))->get('platform'));

    expect($platform->ecs()->getRegion())->toBe('eu-central-1')
        ->and($platform->applicationAutoScaling()->getRegion())->toBe('eu-central-1')
        ->and($platform->cloudWatchLogs()->getRegion())->toBe('eu-central-1')
        ->and($platform->cloudWatch()->getRegion())->toBe('eu-central-1')
        ->and($platform->rds()->getRegion())->toBe('eu-central-1')
        ->and($platform->elastiCache()->getRegion())->toBe('eu-central-1')
        ->and($platform->costExplorer()->getRegion())->toBe('us-east-1');

    $solo = (new AwsApps(['region' => 'eu-west-1', 'apps' => ['solo' => ['cluster' => 'solo']]]))->get('solo');

    expect($factory->forApp($solo)->ecs()->getRegion())->toBe('eu-west-1');
});

it('gives a collector its app\'s configuration and clients', function (): void {
    $this->useTwoAwsApps();

    $aws = app(AwsResolver::class)->forApp('shop');

    expect($aws->app->cluster)->toBe('shop')
        ->and($aws->app->roleArn)->toBe('arn:aws:iam::111111111111:role/shop-ops-read')
        ->and($aws)->toBe(app(AwsClientFactory::class)->forApp(app(AwsApps::class)->get('shop')));
});

it('keeps two apps apart', function (): void {
    $this->useTwoAwsApps();
    $router = $this->routeAws(['ListServices' => ['serviceArns' => []], 'AssumeRole' => AwsFixtures::assumedRole()]);
    $collector = fn (AwsAppClients $aws) => $aws->ecs()->listServices(['cluster' => $aws->app->cluster]);

    $collector(app(AwsResolver::class)->forApp('platform'));
    $collector(app(AwsResolver::class)->forApp('shop'));

    expect($router->calls('ListServices'))->toBe([['cluster' => 'rhoaws'], ['cluster' => 'shop']])
        ->and($router->calls('AssumeRole'))->toHaveCount(1)
        ->and($router->calls('AssumeRole')[0]['RoleArn'])->toBe('arn:aws:iam::111111111111:role/shop-ops-read');
});

it('refuses an unknown app', function (): void {
    $this->useTwoAwsApps();
    $router = $this->routeAws([]);

    expect(fn () => app(AwsResolver::class)->forApp('billing'))
        ->toThrow(UnknownAwsApp::class, '"billing"');

    try {
        app(AwsResolver::class)->forApp('Bad App!');
        $this->fail('Expected UnknownAwsApp.');
    } catch (UnknownAwsApp $e) {
        expect($e->getMessage())->not->toContain('Bad App!');
    }

    expect($router->sent)->toBe([]);
});

it('binds the AWS layer lazily', function (): void {
    $this->refreshApplication();

    foreach ([AwsApps::class, AwsClientFactory::class, AwsResolver::class] as $abstract) {
        expect(app()->bound($abstract))->toBeTrue()
            ->and(app()->resolved($abstract))->toBeFalse();
    }

    $apps = app(AwsApps::class);

    expect($apps->region())->toBe('us-east-1')
        ->and($apps->ids())->toBe([]);
});

it('keeps a host binding made before the provider registers', function (string $abstract, string $how): void {
    $apps = new AwsApps(AwsAppsFixture::twoApps());
    $factory = new AwsClientFactory(new MockHandler);
    $double = match ($abstract) {
        AwsApps::class => $apps,
        AwsClientFactory::class => $factory,
        AwsResolver::class => new AwsResolver($apps, $factory),
    };

    if ($how === 'instance') {
        app()->instance($abstract, $double);
    } else {
        app()->bind($abstract, static fn (): object => $double);
    }

    (new OpsServiceProvider(app()))->register();

    expect(app($abstract))->toBe($double);
})->with([AwsApps::class, AwsClientFactory::class, AwsResolver::class])->with(['instance', 'bind']);

it('caches clients per mapping: the same AwsApp twice shares them', function (): void {
    $factory = new AwsClientFactory(new MockHandler);
    $app = new AwsApp('portal', 'eu-central-1', null, 'shop', [], [], [], null, [], []);
    $same = new AwsApp('portal', 'eu-central-1', null, 'shop', [], [], [], null, [], []);

    expect($factory->forApp($app))->toBe($factory->forApp($app))
        ->and($factory->forApp($same))->toBe($factory->forApp($app))
        ->and((new AwsResolver(new AwsApps(AwsAppsFixture::twoApps()), $factory))->forAwsApp($app))->toBe($factory->forApp($app));
});

it('never shares clients between two mappings with the same id', function (): void {
    $factory = new AwsClientFactory(new MockHandler);
    $shop = new AwsApp('portal', 'eu-central-1', null, 'shop', [], [], [], null, [], []);
    $other = new AwsApp('portal', 'eu-central-1', null, 'other', [], [], [], null, [], []);
    $logs = new AwsApp('portal', 'eu-central-1', null, 'shop', [], [], [], null, [], [], logSources: ['log:1' => ['label' => '/ecs/x', 'log_group' => '/ecs/x', 'stream_prefix' => null]]);

    expect($factory->forApp($other))->not->toBe($factory->forApp($shop))
        ->and($factory->forApp($other)->app->cluster)->toBe('other')
        ->and($factory->forApp($logs))->not->toBe($factory->forApp($shop))
        ->and($factory->forApp($logs)->app->logSources)->toHaveKey('log:1');
});
