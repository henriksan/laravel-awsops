<?php

declare(strict_types=1);

use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Fleet\RegistryAwsMapping;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;

beforeEach(function (): void {
    $this->useTwoAwsApps();
});

/**
 * A registry row as stored, never saved: forceFill sets what a database
 * edit could leave behind, past the registry's checks.
 *
 * @param  array<string, mixed>  $attributes
 */
$row = static fn (array $attributes = []): OpsApp => (new OpsApp)->forceFill(['key' => 'portal', ...$attributes]);

$apps = static fn (): AwsApps => app(AwsApps::class);

it('prefers ops.aws.apps.{key} when it is configured', function () use ($row, $apps): void {
    $config = AwsAppsFixture::twoApps();
    $config['apps']['portal'] = $config['apps']['platform'];
    $this->useAwsConfig($config);

    $app = RegistryAwsMapping::awsApp($row(['aws_cluster' => 'other', 'aws_services' => ['x'], 'aws_log_groups' => ['/ecs/x']]), $apps());

    expect($app)->toBe($apps()->get('portal'))
        ->and($app?->redisGroups)->toBe($apps()->get('platform')->redisGroups)
        ->and($app?->auroraCluster)->toBe($apps()->get('platform')->auroraCluster)
        ->and($app?->logSources)->toBe([])
        ->and(RegistryAwsMapping::source($row(), $apps()))->toBe('config');
});

it('maps registered services with no log group and no container', function () use ($row, $apps): void {
    $r = $row(['aws_cluster' => 'shop', 'aws_services' => ['web', 'worker']]);
    $app = RegistryAwsMapping::awsApp($r, $apps());

    expect($app)->not->toBeNull()
        ->and($app?->id)->toBe('portal')
        ->and($app?->region)->toBe('eu-central-1')
        ->and($app?->cluster)->toBe('shop')
        ->and($app?->services)->toBe([
            'web' => ['label' => 'web', 'service' => 'web', 'container' => '', 'log_group' => null, 'stream_prefix' => null],
            'worker' => ['label' => 'worker', 'service' => 'worker', 'container' => '', 'log_group' => null, 'stream_prefix' => null],
        ])
        ->and($app?->logSources)->toBe([])
        ->and(RegistryAwsMapping::source($r, $apps()))->toBe('registry');
});

it('keeps every log group of a log-only row', function () use ($row, $apps): void {
    $app = RegistryAwsMapping::awsApp($row(['aws_log_groups' => ['/ecs/web', '/ecs/worker']]), $apps());

    expect($app)->not->toBeNull()
        ->and($app?->cluster)->toBeNull()
        ->and($app?->services)->toBe([])
        ->and($app?->logSources)->toBe([
            'log:1' => ['label' => '/ecs/web', 'log_group' => '/ecs/web', 'stream_prefix' => null],
            'log:2' => ['label' => '/ecs/worker', 'log_group' => '/ecs/worker', 'stream_prefix' => null],
        ])
        ->and(array_keys(LiveTail::sources($app)))->toBe(['log:1', 'log:2']);
});

it('drops and pairs none when there are more log groups than services', function () use ($row, $apps): void {
    $app = RegistryAwsMapping::awsApp($row(['aws_services' => ['web'], 'aws_log_groups' => ['/ecs/web', '/ecs/worker', '/aws/lambda/x']]), $apps());

    expect($app?->services['web']['log_group'])->toBeNull()
        ->and(array_column($app?->logSources ?? [], 'log_group'))->toBe(['/ecs/web', '/ecs/worker', '/aws/lambda/x'])
        ->and(array_keys($app?->logSources ?? []))->toBe(['log:1', 'log:2', 'log:3'])
        ->and(array_keys(LiveTail::sources($app)))->toBe(['log:1', 'log:2', 'log:3']);
});

it('pairs none when there are more services than log groups', function () use ($row, $apps): void {
    $app = RegistryAwsMapping::awsApp($row(['aws_services' => ['web', 'worker', 'cron'], 'aws_log_groups' => ['/ecs/web']]), $apps());

    expect(array_keys($app?->services ?? []))->toBe(['web', 'worker', 'cron'])
        ->and(array_unique(array_column($app?->services ?? [], 'log_group')))->toBe([null])
        ->and($app?->logSources)->toBe(['log:1' => ['label' => '/ecs/web', 'log_group' => '/ecs/web', 'stream_prefix' => null]]);
});

it('collapses duplicates', function () use ($row, $apps): void {
    $app = RegistryAwsMapping::awsApp($row(['aws_services' => ['web', 'web'], 'aws_log_groups' => ['/ecs/web', '/ecs/web']]), $apps());

    expect(array_keys($app?->services ?? []))->toBe(['web'])
        ->and(array_keys($app?->logSources ?? []))->toBe(['log:1']);
});

it('drops invalid entries edited into the database', function () use ($row, $apps): void {
    $app = RegistryAwsMapping::awsApp($row(['aws_cluster' => 'bad cluster!', 'aws_services' => [1, 'web', 'a b'], 'aws_log_groups' => [null, '/ecs/web', 'bad name!']]), $apps());

    expect($app?->cluster)->toBeNull()
        ->and(array_keys($app?->services ?? []))->toBe(['web'])
        ->and(array_column($app?->logSources ?? [], 'log_group'))->toBe(['/ecs/web']);
});

it('does not map the registry\'s queues', function () use ($row, $apps): void {
    $app = RegistryAwsMapping::awsApp($row(['aws_cluster' => 'shop', 'aws_queues' => ['emails']]), $apps());

    expect($app?->queues)->toBe([])
        ->and($app?->redisGroups)->toBe([])
        ->and($app?->auroraCluster)->toBeNull()
        ->and($app?->alarmPrefixes)->toBe([])
        ->and($app?->costTags)->toBe([]);
});

it('gives no mapping, never another role, for an invalid role ARN', function () use ($row, $apps): void {
    $r = $row(['aws_cluster' => 'shop', 'aws_services' => ['web'], 'aws_role_arn' => 'arn:aws:iam::12:user/x']);

    expect(RegistryAwsMapping::awsApp($r, $apps()))->toBeNull()
        ->and(RegistryAwsMapping::source($r, $apps()))->toBeNull();

    $valid = $row(['aws_cluster' => 'shop', 'aws_role_arn' => 'arn:aws:iam::123456789012:role/ops-read']);

    expect(RegistryAwsMapping::awsApp($valid, $apps())?->roleArn)->toBe('arn:aws:iam::123456789012:role/ops-read');
});

it('gives no mapping without a cluster, valid services or valid log groups', function () use ($row, $apps): void {
    $r = $row(['aws_services' => ['a b'], 'aws_log_groups' => ['bad name!']]);

    expect(RegistryAwsMapping::awsApp($r, $apps()))->toBeNull()
        ->and(RegistryAwsMapping::source($r, $apps()))->toBeNull()
        ->and(RegistryAwsMapping::awsApp($row(), $apps()))->toBeNull();
});

it('gives configured apps no log-only sources', function (): void {
    expect(AwsApp::fromArray('platform', 'eu-central-1', AwsAppsFixture::twoApps()['apps']['platform'])->logSources)->toBe([]);
});
