<?php

declare(strict_types=1);

use Aws\ApplicationAutoScaling\ApplicationAutoScalingClient;
use Aws\CloudWatch\CloudWatchClient;
use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\CostExplorer\CostExplorerClient;
use Aws\Credentials\Credentials;
use Aws\Ecs\EcsClient;
use Aws\ElastiCache\ElastiCacheClient;
use Aws\Rds\RdsClient;
use Aws\SecretsManager\SecretsManagerClient;
use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsAppOperations;
use LaravelAwsOps\Aws\AwsClientFactory;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ScalingPolicy;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Logs\LogsInsights;
use LaravelAwsOps\Logs\QueryTemplate;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use LaravelAwsOps\Tests\Support\LogFixtures;
use LaravelAwsOps\Tests\Support\PackageFiles;
use LaravelAwsOps\Tests\Support\ReadOnlyScan;

/*
 * The read layer's read-only guarantee: AwsAppClients::ReadOperations is the
 * only set of AWS operations it may send, per client. Proven three ways: the
 * list itself (exact, reads only, real operations), every collector of both
 * apps run through one router, and a static scan of src/.
 *
 * The one carve-out is the write layer, exactly one file
 * ($writeLayerFiles): it calls exactly AwsAppOperations::WriteOperations,
 * and nothing else in src calls a write or names Secrets Manager.
 */

/** The only files in src allowed to call AWS writes or name Secrets Manager. */
$writeLayerFiles = ['src/Aws/AwsAppOperations.php'];

/** Every operation of the read clients' API models and Secrets Manager's, keyed by name. */
$readAndSecretsOperationNames = static function (AwsAppClients $clients): array {
    $secrets = new SecretsManagerClient(['region' => 'eu-central-1', 'version' => 'latest', 'credentials' => new Credentials('test', 'test')]);
    $names = ReadOnlyScan::operationNames($clients);

    foreach (array_keys($secrets->getApi()->getOperations()) as $operation) {
        $names[(string) $operation] = true;
    }

    return $names;
};

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'));
    $this->useAwsConfig(AwsAppsFixture::isolated());

    foreach (['default', 'queue', 'shop-queue', 'shop-cache'] as $connection) {
        $this->fakeRedisConnection($connection);
    }
});

it('allows exactly these read operations', function (): void {
    expect(AwsAppClients::ReadOperations)->toBe([
        EcsClient::class => ['DescribeServices', 'ListTasks', 'DescribeTasks'],
        ApplicationAutoScalingClient::class => ['DescribeScalableTargets', 'DescribeScalingPolicies', 'DescribeScalingActivities'],
        CloudWatchLogsClient::class => ['StartQuery', 'GetQueryResults', 'StopQuery', 'FilterLogEvents'],
        CloudWatchClient::class => ['GetMetricData', 'DescribeAlarms', 'DescribeAlarmHistory'],
        RdsClient::class => ['DescribeDBClusters', 'DescribeDBInstances'],
        ElastiCacheClient::class => ['DescribeReplicationGroups'],
        CostExplorerClient::class => ['GetCostAndUsage', 'GetCostForecast'],
    ])->and(AwsClientFactory::StsOperations)->toBe(['AssumeRole']);
});

it('covers every client and names real operations', function (): void {
    $clients = $this->awsClients('platform');
    $accessors = ReadOnlyScan::accessors();

    expect($accessors)->toHaveCount(7)
        ->and(array_values($accessors))->toEqualCanonicalizing(array_keys(AwsAppClients::ReadOperations));

    foreach ($accessors as $accessor => $class) {
        $client = $clients->{$accessor}();

        expect($client)->toBeInstanceOf($class);

        foreach (AwsAppClients::ReadOperations[$class] as $operation) {
            expect($client->getApi()->hasOperation($operation))->toBeTrue("{$class} has no {$operation}")
                ->and(preg_match('/^(Describe|List|Get|Filter)[A-Z]|^(StartQuery|StopQuery)$/', $operation))->toBe(1, "{$operation} is not a read")
                ->and(preg_match('/^(Put|Update|Delete|Create|Set|Register|Deregister|Modify|Reboot|Failover|Tag|Untag|Enable|Disable|Run|Execute|Reset|Restore|Promote|Purge|Batch)/', $operation))->toBe(0, "{$operation} looks like a write");
        }
    }
});

it('sends only allow-listed operations, per client, from every collector of both apps', function (): void {
    $router = $this->routeAws(IsolationFixtures::routes());
    $apps = ['platform' => $this->awsClients('platform'), 'shop' => $this->awsClients('shop')];
    $sleep = function (int $microseconds): void {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMicroseconds($microseconds));
    };

    foreach ($apps as $id => $clients) {
        foreach (IsolationFixtures::readEverything($clients, function (int $microseconds): void {}) as $name => $outcome) {
            if ($outcome instanceof ReadOutcome) {
                expect($outcome->isOk())->toBeTrue("{$id} {$name}: {$outcome->message}");
            }
        }
    }

    // A query that keeps running until the deadline, so StopQuery is sent too.
    $router->route('GetQueryResults', LogFixtures::insightsResults([['2026-11-26 11:59:00.000', 'rho/rho/x', 'so far']], 'Running'))
        ->route('StopQuery', ['success' => true]);
    $logs = (new LogsInsights($apps['platform'], new LogRedactor, $sleep))
        ->query((string) array_key_first($apps['platform']->app->services), QueryTemplate::Recent, CarbonImmutable::now()->subMinutes(15), CarbonImmutable::now());

    expect($logs->data->status)->toBe('Timeout');

    $classes = [];

    foreach (ReadOnlyScan::accessors() as $accessor => $class) {
        $classes[$apps['platform']->{$accessor}()->getApi()->getEndpointPrefix()] = $class;
    }

    expect($classes)->toHaveCount(7)->toHaveKeys(['ecs', 'monitoring', 'logs', 'ce']);

    $sent = [];

    foreach ($router->sent as $request) {
        $sent[] = $request['name'];

        if ($request['endpoint'] === 'sts') {
            expect(AwsClientFactory::StsOperations)->toContain($request['name']);

            continue;
        }

        expect(array_key_exists($request['endpoint'], $classes))->toBeTrue("unknown endpoint {$request['endpoint']}")
            ->and(AwsAppClients::ReadOperations[$classes[$request['endpoint']]])->toContain($request['name']);
    }

    expect(array_values(array_unique($sent)))->toEqualCanonicalizing([...array_merge(...array_values(AwsAppClients::ReadOperations)), ...AwsClientFactory::StsOperations]);
});

it('calls no operation outside the allow-list anywhere in src, except exactly the write layer, which calls exactly the write list', function () use ($writeLayerFiles, $readAndSecretsOperationNames): void {
    $operations = ReadOnlyScan::operationNames($this->awsClients('platform'));
    $allowed = array_merge(...array_values(AwsAppClients::ReadOperations));
    $accessors = ReadOnlyScan::accessors();
    $carvedOut = array_map(PackageFiles::path(...), $writeLayerFiles);
    $files = PackageFiles::phpFiles(['src']);

    expect($operations)->toHaveKeys(['StopTask', 'UpdateService', 'PutMetricAlarm', 'DescribeServices', 'FilterLogEvents', 'GetCostAndUsage'])
        ->and($files)->toContain(PackageFiles::path('src/Alarms/CloudWatchAlarms.php'))
        ->and($writeLayerFiles)->toBe(['src/Aws/AwsAppOperations.php'])
        ->and($files)->toContain(...$carvedOut);

    // The carve-out: exactly the write list, scanned against the read clients' and Secrets Manager's operations.
    $writeSource = (string) file_get_contents($carvedOut[0]);

    expect(ReadOnlyScan::operationsCalled($writeSource, $readAndSecretsOperationNames($this->awsClients('platform'))))
        ->toEqualCanonicalizing(array_merge(...array_values(AwsAppOperations::WriteOperations)));

    $clientCalls = 0;

    foreach (array_diff($files, $carvedOut) as $file) {
        $source = (string) file_get_contents($file);
        $unlisted = array_values(array_diff(ReadOnlyScan::operationsCalled($source, $operations), $allowed));

        expect($unlisted)->toBe([], "{$file} calls ".implode(', ', $unlisted));

        foreach (ReadOnlyScan::clientCalls($source) as [$accessor, $operation]) {
            $clientCalls++;

            expect(AwsAppClients::ReadOperations[$accessors[$accessor]])->toContain($operation);
        }
    }

    expect($clientCalls)->toBeGreaterThan(0);
});

it('detects what it is meant to catch', function (): void {
    $operations = ReadOnlyScan::operationNames($this->awsClients('platform'));

    expect(ReadOnlyScan::operationsCalled('$aws->ecs()->stopTask([]); $logs->filterLogEvents([]); $ecs->deleteService([]); $cw->putMetricAlarm([]);', $operations))
        ->toBe(['StopTask', 'FilterLogEvents', 'DeleteService', 'PutMetricAlarm'])
        ->and(ReadOnlyScan::operationsCalled("\$x->update([]); \$ecs->getPaginator('ListTasks', [])", $operations))->toBe(['ListTasks'])
        ->and(ReadOnlyScan::clientCalls('$this->aws->cloudWatch()->putMetricAlarm([])'))->toBe([['cloudWatch', 'PutMetricAlarm']]);
});

it('never names DescribeTaskDefinition or SSM in src, nor Secrets Manager outside the write layer, which does', function () use ($writeLayerFiles): void {
    $files = PackageFiles::phpFiles(['src']);
    $carvedOut = array_map(PackageFiles::path(...), $writeLayerFiles);
    $secretsPattern = '/SecretsManager|getSecretValue|putSecretValue/i';

    expect($files)->not->toBeEmpty()
        ->and($writeLayerFiles)->toHaveCount(1);

    foreach (['/describe_?task_?definition/i', '/\\\\Ssm\\\\|SsmClient|getParameter/i'] as $pattern) {
        expect(PackageFiles::matching($files, $pattern))->toBe([], "src matches {$pattern}");
    }

    expect(PackageFiles::matching(array_values(array_diff($files, $carvedOut)), $secretsPattern))->toBe([], "src matches {$secretsPattern}")
        ->and(PackageFiles::matching($carvedOut, $secretsPattern))->toBe($carvedOut);
});

it('allows exactly these write operations, in one class', function (): void {
    expect(AwsAppOperations::WriteOperations)->toBe([
        EcsClient::class => ['StopTask', 'UpdateService'],
        ApplicationAutoScalingClient::class => ['RegisterScalableTarget', 'PutScalingPolicy'],
        SecretsManagerClient::class => ['GetSecretValue', 'PutSecretValue'],
    ]);

    foreach (AwsAppOperations::WriteOperations as $class => $operations) {
        $client = new $class(['region' => 'eu-central-1', 'version' => 'latest', 'credentials' => new Credentials('test', 'test')]);

        foreach ($operations as $operation) {
            expect($client->getApi()->hasOperation($operation))->toBeTrue("{$class} has no {$operation}");
        }
    }

    // A write is on no read list.
    expect(array_intersect(array_merge(...array_values(AwsAppOperations::WriteOperations)), array_merge(...array_values(AwsAppClients::ReadOperations))))->toBe([]);
});

it('sends only write-listed operations from the write layer', function (): void {
    $this->useAwsConfig(AwsAppsFixture::hosted());
    $router = $this->routeAws([
        'StopTask' => ['task' => []],
        'UpdateService' => ['service' => []],
        'RegisterScalableTarget' => [],
        'PutScalingPolicy' => ['PolicyARN' => 'arn:x'],
        'GetSecretValue' => ['VersionId' => 'v1', 'SecretString' => '{}'],
        'PutSecretValue' => ['VersionId' => 'v2'],
    ]);
    $operations = app(AwsResolver::class)->hostingOperations();
    $target = new ScalableTarget('service/rhoaws/rhoaws', 1, 4, []);
    $policy = new ScalingPolicy('rhoaws-cpu', ScalingPolicy::TargetTracking, ['TargetValue' => 60.0]);

    expect($operations)->toBeInstanceOf(AwsAppOperations::class);

    $outcomes = [
        $operations->stopServiceTask('rhoaws', str_repeat('a', 32), 'test'),
        $operations->forceNewDeployment('rhoaws'),
        $operations->setDesiredCount('rhoaws', 2),
        $operations->setCapacity($target, 1, 4),
        $operations->setPolicyTargetValue($target, $policy, 50.0),
        $operations->secretValue('rhoaws/platform-settings'),
        $operations->writeSecret('rhoaws/platform-settings', '{}'),
    ];

    foreach ($outcomes as $outcome) {
        expect($outcome->isOk())->toBeTrue((string) $outcome->message);
    }

    $endpoints = ['ecs' => EcsClient::class, 'application-autoscaling' => ApplicationAutoScalingClient::class, 'autoscaling' => ApplicationAutoScalingClient::class, 'secretsmanager' => SecretsManagerClient::class];

    expect($router->sent)->toHaveCount(7);

    foreach ($router->sent as $request) {
        expect(array_key_exists($request['endpoint'], $endpoints))->toBeTrue("unexpected endpoint {$request['endpoint']}")
            ->and(AwsAppOperations::WriteOperations[$endpoints[$request['endpoint']]])->toContain($request['name']);
    }

    expect(array_values(array_unique(array_column($router->sent, 'name'))))
        ->toEqualCanonicalizing(array_merge(...array_values(AwsAppOperations::WriteOperations)));
});

it('builds the write client only for the hosting app', function (): void {
    $files = PackageFiles::phpFiles(['src']);

    expect(PackageFiles::matching($files, '/\boperationsFor\s*\(/'))->toEqualCanonicalizing([
        PackageFiles::path('src/Aws/AwsClientFactory.php'),
        PackageFiles::path('src/Aws/AwsResolver.php'),
    ])
        // Its one call is on the hosting app, inside hostingOperations(), which takes no app id.
        ->and(substr_count((string) file_get_contents(PackageFiles::path('src/Aws/AwsResolver.php')), 'operationsFor('))->toBe(1)
        ->and((string) file_get_contents(PackageFiles::path('src/Aws/AwsResolver.php')))->toMatch('/\$app = \$this->apps->hostingApp\(\);\s+return \$app === null \? null : \$this->factory->operationsFor\(\$app\);/')
        ->and((new ReflectionMethod(AwsResolver::class, 'hostingOperations'))->getNumberOfParameters())->toBe(0);
});

it('builds AWS clients only in the AWS layer', function (): void {
    $files = PackageFiles::phpFiles(['src']);
    $matching = PackageFiles::matching($files, '/new\s+(?:\\\\?Aws\\\\[\w\\\\]+|\w*Client)\b|Aws\\\\Sdk\b/');

    expect($matching)->toContain(PackageFiles::path('src/Aws/AwsClientFactory.php'));

    foreach ($matching as $file) {
        expect(str_starts_with($file, PackageFiles::path('src/Aws/')))->toBeTrue("{$file} builds its own AWS client");
    }
});
