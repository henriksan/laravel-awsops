<?php

declare(strict_types=1);

use LaravelAwsOps\Aws\AwsAppOperations;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;

/*
 * ops.aws.hosting_app: the one app the console writes to, named explicitly,
 * never derived; and its write client, built with the console's own
 * credentials and refusing anything that is not the hosting app's.
 */

it('has no hosting app by default', function (): void {
    $this->useTwoAwsApps();
    $router = $this->routeAws([]);

    expect(app(AwsApps::class)->hostingApp())->toBeNull()
        ->and(app(AwsResolver::class)->hostingOperations())->toBeNull()
        ->and(app(AwsResolver::class)->hostingClients())->toBeNull()
        ->and($router->sent)->toBe([]);
});

it('parses hosting_app strictly', function (mixed $value, ?string $message): void {
    $config = AwsAppsFixture::twoApps();
    $config['hosting_app'] = $value;

    if ($message !== null) {
        expect(fn () => new AwsApps($config))->toThrow(InvalidArgumentException::class, $message);

        return;
    }

    expect((new AwsApps($config))->hostingApp())->toBeNull();
})->with([
    'an unknown id' => ['nope', 'ops.aws.hosting_app: not a configured app.'],
    'not a string' => [42, 'ops.aws.hosting_app: an app id.'],
    'empty' => ['', null],
    'null' => [null, null],
]);

it('names the hosting app it is given', function (): void {
    expect((new AwsApps(AwsAppsFixture::hosted('shop')))->hostingApp()?->id)->toBe('shop')
        ->and((new AwsApps(AwsAppsFixture::hosted()))->hostingApp()?->id)->toBe('platform');
});

it('never derives the hosting app from ops.console.app or the first app', function (): void {
    config()->set('ops.console.app', 'shop');
    $this->useTwoAwsApps();

    expect(app(AwsApps::class)->hostingApp())->toBeNull()
        ->and(app(AwsResolver::class)->hostingOperations())->toBeNull();
});

it('parses per-app secrets and refuses a restart_service that is not a service key', function (): void {
    $apps = new AwsApps(AwsAppsFixture::hosted());

    expect($apps->get('platform')->secrets)->toBe([
        'settings' => ['label' => 'Platform settings', 'secret' => 'rhoaws/platform-settings', 'restart_service' => 'platform', 'note' => null],
    ])
        ->and($apps->get('shop')->secrets['settings']['restart_service'])->toBe('web');

    $config = AwsAppsFixture::hosted();
    $config['apps']['shop']['secrets']['settings']['restart_service'] = 'secret-restart-target';

    try {
        new AwsApps($config);
        $this->fail('A restart_service that is not a service key was accepted.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe('ops.aws.apps.shop.secrets.settings.restart_service: not a key of services.')
            ->not->toContain('secret-restart-target');
    }

    $config = AwsAppsFixture::hosted();
    unset($config['apps']['shop']['secrets']['settings']['secret']);

    expect(fn () => new AwsApps($config))->toThrow(InvalidArgumentException::class, 'ops.aws.apps.shop.secrets.settings.secret: required.');
});

it("writes with the console's own credentials, never an app's role_arn", function (): void {
    $config = AwsAppsFixture::hosted();
    $config['apps']['platform']['role_arn'] = 'arn:aws:iam::123456789012:role/platform-ops-read';
    $this->useAwsConfig($config);
    $router = $this->routeAws([
        'StopTask' => ['task' => []],
        'DescribeServices' => ['services' => []],
        'AssumeRole' => AwsFixtures::assumedRole(),
    ]);

    $outcome = app(AwsResolver::class)->hostingOperations()?->stopServiceTask('rhoaws', str_repeat('a', 32), 'test');

    expect($outcome?->isOk())->toBeTrue()
        ->and($router->calls('StopTask'))->toHaveCount(1)
        ->and(array_column($router->sent, 'endpoint'))->not->toContain('sts')
        ->and($router->calls('AssumeRole'))->toBe([]);

    // Positive control: a read of the same app assumes its role.
    $this->awsClients('platform')->ecs()->describeServices(['cluster' => 'rhoaws', 'services' => ['rhoaws']]);

    expect($router->calls('AssumeRole'))->toHaveCount(1)
        ->and($router->calls('AssumeRole')[0]['RoleArn'])->toBe('arn:aws:iam::123456789012:role/platform-ops-read');
});

it("refuses a service or secret that is not the hosting app's", function (): void {
    $this->useAwsConfig(AwsAppsFixture::hosted());
    $router = $this->routeAws([]);
    $operations = app(AwsResolver::class)->hostingOperations();

    expect($operations)->toBeInstanceOf(AwsAppOperations::class)
        ->and($operations?->app->id)->toBe('platform');

    $restart = $operations?->forceNewDeployment('shop-web');
    $secret = $operations?->secretValue('shop/settings');
    $write = $operations?->writeSecret('shop/settings', '{}');

    expect($restart?->isOk())->toBeFalse()
        ->and($restart?->message)->toBe(AwsAppOperations::UnknownService)
        ->and($secret?->isOk())->toBeFalse()
        ->and($secret?->message)->toBe(AwsAppOperations::UnknownSecret)
        ->and($write?->isOk())->toBeFalse()
        ->and($router->sent)->toBe([]);
});

it('refuses a database-looking secret even when configured', function (string $secretId): void {
    $config = AwsAppsFixture::hosted();
    $config['apps']['platform']['secrets']['db'] = ['secret' => $secretId];
    $this->useAwsConfig($config);
    $router = $this->routeAws([]);
    $operations = app(AwsResolver::class)->hostingOperations();

    expect($operations?->secretValue($secretId)?->isOk())->toBeFalse()
        ->and($operations?->writeSecret($secretId, '{}')?->isOk())->toBeFalse()
        ->and($router->sent)->toBe([]);
})->with(['platform-db', 'rds!cluster-0123', 'platform-db/credentials', 'platform-database']);

it('reads a secret version and keeps its value out of dumps and serialization', function (): void {
    $this->useAwsConfig(AwsAppsFixture::hosted());
    $this->routeAws(['GetSecretValue' => ['VersionId' => 'v1', 'CreatedDate' => new DateTimeImmutable('2026-12-01T10:00:00Z'), 'SecretString' => '{"KEY":"'.SECRET.'"}']]);

    $value = app(AwsResolver::class)->hostingOperations()?->secretValue('rhoaws/platform-settings')->data;

    expect($value?->versionId)->toBe('v1')
        ->and($value?->createdAt?->toIso8601String())->toBe('2026-12-01T10:00:00+00:00')
        ->and($value?->secretString)->toContain(SECRET)
        ->and(print_r($value, true))->not->toContain(SECRET)
        ->and(var_export($value?->__debugInfo(), true))->not->toContain(SECRET)
        ->and(fn () => serialize($value))->toThrow(LogicException::class);
});

it('reads a missing secret as null', function (): void {
    $this->useAwsConfig(AwsAppsFixture::hosted());
    $this->routeAws(['GetSecretValue' => AwsFixtures::error('GetSecretValue', 'ResourceNotFoundException')]);

    $outcome = app(AwsResolver::class)->hostingOperations()?->secretValue('rhoaws/platform-settings');

    expect($outcome?->isOk())->toBeTrue()
        ->and($outcome?->data)->toBeNull();
});
