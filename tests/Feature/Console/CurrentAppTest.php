<?php

declare(strict_types=1);

use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Console\ConsoleReads;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\IsolationFixtures;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
});

it('picks ops.console.app when it is configured, else the first configured app', function (): void {
    $this->useTwoAwsApps();

    $current = app(CurrentApp::class);

    expect($current->id())->toBe('platform')
        ->and($current->app()?->id)->toBe('platform')
        ->and($current->problem())->toBeNull();

    config()->set('ops.console.app', 'shop');

    expect($current->id())->toBe('shop')
        ->and($current->app()?->cluster)->toBe('shop')
        ->and($current->problem())->toBeNull();

    config()->set('ops.console.app', '');

    expect($current->id())->toBe('platform');
});

it('reports no app configured with an empty ops.aws.apps', function (): void {
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => []]);

    $current = app(CurrentApp::class);

    expect($current->id())->toBeNull()
        ->and($current->app())->toBeNull()
        ->and($current->problem())->toBe('No AWS app is configured (ops.aws.apps).')
        ->and(app(ConsoleReads::class)->clients())->toBeNull()
        ->and(app(ConsoleReads::class)->inventory())->toBeNull()
        ->and(app(ConsoleReads::class)->queueDepths())->toBeNull();
});

it('reports an unknown ops.console.app without throwing', function (): void {
    $this->useTwoAwsApps();
    config()->set('ops.console.app', 'nope');

    $current = app(CurrentApp::class);

    // Never another app in its place.
    expect($current->id())->toBeNull()
        ->and($current->app())->toBeNull()
        ->and($current->problem())->toBe('ops.console.app names no configured app.');
});

it('reports an invalid ops.aws without throwing and without the configured value', function (): void {
    $config = AwsAppsFixture::twoApps();
    $config['apps']['platform']['role_arn'] = 'not-an-arn';
    $this->useAwsConfig($config);

    $current = app(CurrentApp::class);

    expect($current->id())->toBeNull()
        ->and($current->app())->toBeNull()
        ->and($current->problem())->toContain('ops.aws is not valid:')
        ->toContain('ops.aws.apps.platform.role_arn')
        ->not->toContain('not-an-arn');
});

it('gives each collector the current app\'s clients', function (): void {
    $this->useTwoAwsApps();
    config()->set('ops.console.app', 'shop');
    $router = $this->routeAws(IsolationFixtures::routes());
    app()->instance(ConsoleReads::class, new ConsoleReads(app(CurrentApp::class), app(AwsResolver::class), static function (int $microseconds): void {}));

    $reads = app(ConsoleReads::class);

    expect($reads->clients()?->app->id)->toBe('shop');

    $reads->inventory()?->services();

    $describe = array_values(array_filter($router->sent, static fn (array $sent): bool => $sent['name'] === 'DescribeServices'));

    expect($describe)->not->toBeEmpty()
        ->and(array_unique(array_column(array_column($describe, 'args'), 'cluster')))->toBe(['shop'])
        ->and($reads->queueDepths())->not->toBeNull()
        ->and($reads->nodeHealth())->not->toBeNull()
        ->and($reads->nodeHistory())->not->toBeNull()
        ->and($reads->scaling())->not->toBeNull()
        ->and($reads->insights())->not->toBeNull()
        ->and($reads->liveTail())->not->toBeNull()
        ->and($reads->alarms())->not->toBeNull()
        ->and($reads->costs())->not->toBeNull()
        ->and($reads->valkey())->not->toBeNull()
        ->and($reads->aurora())->not->toBeNull();
});

/**
 * A paired app's registry row with only the AWS fields that matter here.
 *
 * @param  array<string, mixed>  $aws
 */
$pair = static fn (string $key, array $aws = []): OpsApp => OpsApp::query()->create([
    'key' => $key,
    'name' => ucfirst($key),
    'base_url' => "https://{$key}.test",
    'environment' => 'production',
    'agent_public_key' => base64_encode(str_repeat('k', 32)),
    'agent_key_id' => hash('sha256', $key),
    'scopes' => ['read'],
    'status' => AppStatus::Trusted,
    ...$aws,
]);

it('behaves exactly like no selection when self is selected', function (): void {
    $this->useTwoAwsApps();
    config()->set('ops.console.app', 'shop');
    app(SelectedApp::class)->select('self');

    $current = app(CurrentApp::class);

    expect($current->id())->toBe('shop')
        ->and($current->app()?->cluster)->toBe('shop')
        ->and($current->problem())->toBeNull()
        ->and($current->isSelf())->toBeTrue()
        ->and($current->mappingSource())->toBe('config');

    config()->set('ops.console.app', 'nope');

    expect($current->id())->toBeNull()
        ->and($current->problem())->toBe('ops.console.app names no configured app.');
});

it('uses ops.aws.apps.{key} for a selected app that has it', function () use ($pair): void {
    $config = AwsAppsFixture::twoApps();
    $config['apps']['portal'] = $config['apps']['shop'];
    $this->useAwsConfig($config);
    $pair('portal', ['aws_cluster' => 'other']);
    app(SelectedApp::class)->select('portal');

    $current = app(CurrentApp::class);

    expect($current->id())->toBe('portal')
        ->and($current->app()?->cluster)->toBe('shop')
        ->and($current->problem())->toBeNull()
        ->and($current->isSelf())->toBeFalse()
        ->and($current->mappingSource())->toBe('config');
});

it('never shows another app for a selected app without a row', function (): void {
    $this->useTwoAwsApps();
    app(SelectedApp::class)->select('gone');

    $current = app(CurrentApp::class);

    expect($current->id())->toBeNull()
        ->and($current->app())->toBeNull()
        ->and($current->problem())->toBe('There is no app gone.')
        ->and($current->mappingSource())->toBeNull()
        ->and(app(ConsoleReads::class)->clients())->toBeNull();
});

it('says how to map a selected app without a mapping, naming no value', function () use ($pair): void {
    $this->useTwoAwsApps();
    $pair('portal', ['aws_role_arn' => 'arn:aws:iam::123456789012:role/secret-role']);
    app(SelectedApp::class)->select('portal');

    $current = app(CurrentApp::class);

    expect($current->id())->toBeNull()
        ->and($current->app())->toBeNull()
        ->and($current->problem())->toBe('No AWS mapping for portal: configure ops.aws.apps.portal, or remove the app and add it again with its cluster, services or log groups.')
        ->not->toContain('secret-role')
        ->not->toContain('rhoaws')
        ->not->toContain('123456789012');
});

it('reads a registry-mapped app with its own cluster', function () use ($pair): void {
    $this->useTwoAwsApps();
    $pair('portal', ['aws_cluster' => 'shop', 'aws_services' => ['web']]);
    app(SelectedApp::class)->select('portal');
    $router = $this->routeAws(IsolationFixtures::routes());
    app()->instance(ConsoleReads::class, new ConsoleReads(app(CurrentApp::class), app(AwsResolver::class), static function (int $microseconds): void {}));

    $reads = app(ConsoleReads::class);

    expect($reads->clients()?->app->id)->toBe('portal')
        ->and(app(CurrentApp::class)->mappingSource())->toBe('registry');

    $reads->inventory()?->services();

    $clusters = array_column(array_column(array_values(array_filter($router->sent, static fn (array $sent): bool => in_array($sent['name'], ['ListServices', 'DescribeServices'], true))), 'args'), 'cluster');

    expect($clusters)->not->toBeEmpty()
        ->and(array_values(array_unique($clusters)))->toBe(['shop'])
        ->and($router->calls('AssumeRole'))->toBe([]);
});
