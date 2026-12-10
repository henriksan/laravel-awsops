<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use LaravelAwsOps\Console\ConsoleReads;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Audit;
use LaravelAwsOps\Filament\Pages\Nodes;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use LaravelAwsOps\Tests\Support\NodeHealthFixtures;
use LaravelAwsOps\Tests\Support\NodesFixtures;
use Livewire\Livewire;

// The page half of the platform module's NodesTest and NodeHealthTest. The
// module's page showed both of its apps' services at once; the console shows
// the current app (CurrentApp) only, so these tests assert that app.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator();
});

/** The autoscaling replies the page reads after the inventory. */
$scalingReplies = static fn (): array => [
    AwsFixtures::expect('DescribeScalableTargets', ['ScalableTargets' => [
        ['ServiceNamespace' => 'ecs', 'ResourceId' => 'service/rhoaws/rhoaws', 'ScalableDimension' => 'ecs:service:DesiredCount', 'MinCapacity' => 2, 'MaxCapacity' => 8],
    ]]),
    AwsFixtures::expect('DescribeScalingPolicies', ['ScalingPolicies' => [NodesFixtures::cpuPolicy()]]),
];

it('shows each configured service with desired/running/pending counts and task rows', function () use ($scalingReplies): void {
    $aws = $this->fakeAws(...NodesFixtures::bothServicesReplies(), ...$scalingReplies());

    $this->get('/ops/self/nodes')
        ->assertOk()
        ->assertSeeInOrder(['RHO', 'rhoaws', '2/2 running', 'rhoaws:412'])
        ->assertSee(['aaa111', 'aaa222', 'unhealthy', NodesFixtures::RhoDigest, '10.0.1.23'])
        ->assertSeeInOrder(['Platform', 'rhoaws-platform', '1/1 running', 'rhoaws-platform:87', 'ppp111'])
        ->assertSee(['Platform ops', '0/1 running', 'this console', 'Portal', '0/0 running'])
        ->assertSee(['Autoscaling', 'Min', '8', 'rhoaws-cpu', 'ECSServiceAverageCPUUtilization'])
        ->assertSee('has reached a steady state.')
        // Read-only here: no action of any kind.
        ->assertDontSee(['Stop task', 'Restart service', 'Edit min/max', 'Set desired now', 'Unlock for 5 minutes']);

    expect($aws->count())->toBe(0);

    $pending = AwsFixtures::service('rhoaws', 3, 2, 412);
    $pending['pendingCount'] = 1;
    $this->routeAws(NodeHealthFixtures::routes(['DescribeServices' => ['services' => [$pending]]]));
    // A new request: ConsoleReads (scoped) builds its clients on the new factory.
    $this->app->forgetInstance(ConsoleReads::class);

    $this->get('/ops/self/nodes')->assertOk()->assertSee(['2/3 running', '1 pending'])->assertSee('missing');
});

it('shows CPU and task-count history for the requested range and falls back to the default range on an unknown value', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-26T12:00:00Z'));
    $aws = $this->routeAws(IsolationFixtures::routes());
    Filament::setCurrentPanel('ops');

    $page = Livewire::test(Nodes::class)
        ->assertSee('Loading history')
        ->call('loadHistory')
        ->assertSee(['Running tasks (last hour)', 'CPU % (last hour)'])
        ->assertSee('data-node-history="1h"', false);

    expect($aws->calls('GetMetricData'))->toHaveCount(1)
        ->and($aws->calls('GetMetricData')[0]['MetricDataQueries'][0]['MetricStat']['Period'])->toBe(60);

    $page->set('range', '6h')
        ->assertSet('range', '6h')
        ->assertSee(['Running tasks (last 6 hours)', 'CPU % (last 6 hours)']);

    expect($aws->calls('GetMetricData'))->toHaveCount(2)
        ->and($aws->calls('GetMetricData')[1]['MetricDataQueries'][0]['MetricStat']['Period'])->toBe(300);

    // Kept a minute per app and range: no new read.
    $page->call('$refresh');
    expect($aws->calls('GetMetricData'))->toHaveCount(2);

    $page->set('range', '7d')->assertSet('range', '1h')->assertSee('data-node-history="1h"', false);

    Livewire::withQueryParams(['range' => 'bogus'])
        ->test(Nodes::class)
        ->call('loadHistory')
        ->assertSee('data-node-history="1h"', false);
});

it('shows health from the cached report and the "at max since" badge for the current app only', function (): void {
    $this->useAwsConfig(NodeHealthFixtures::awsConfig());
    $this->travelTo(CarbonImmutable::parse('2026-11-29T12:00:00Z'));
    $foreign = ['ResourceId' => 'service/shop/shop-web', 'StartTime' => '2026-11-29T11:55:00Z', 'NotScaledReasons' => [['Code' => 'AlreadyAtMaxCapacity']]];
    $aws = $this->routeAws(NodeHealthFixtures::routes([
        // AWS filters by ResourceId; this reply also carries another app's activity, which must not count.
        'DescribeScalingActivities' => fn (array $args): array => ['ScalingActivities' => $args['ResourceId'] === 'service/rhoaws/rhoaws'
            ? [['ResourceId' => 'service/rhoaws/rhoaws', 'StartTime' => '2026-11-29T11:40:00Z', 'NotScaledReasons' => [['Code' => 'AlreadyAtMaxCapacity', 'MaxCapacity' => 2]]], $foreign]
            : [$foreign]],
    ]));
    Filament::setCurrentPanel('ops');

    $html = Livewire::test(Nodes::class)
        ->assertSee('Loading node health')
        ->call('loadHealth')
        ->assertSee(['Node health', 'aaa111', 'aaa222', 'ppp111', '97.7 %', 'at max capacity', '2 of max 2', 'wanted more 20 minutes ago'])
        ->html();

    expect(substr_count($html, 'data-at-max-since'))->toBe(1)
        ->and($aws->calls('StartQuery'))->toHaveCount(1)
        ->and($aws->calls('DescribeScalingActivities'))->not->toBe([]);

    foreach ($aws->calls('DescribeScalingActivities') as $call) {
        expect($call['ResourceId'])->toStartWith('service/rhoaws/');
    }

    // A second operator's page reads the report from the cache.
    Livewire::test(Nodes::class)->call('loadHealth')->assertSee('wanted more 20 minutes ago');

    expect($aws->calls('StartQuery'))->toHaveCount(1);
});

it('shows the read error text instead of failing when DescribeServices is denied', function (): void {
    $aws = $this->routeAws(['DescribeServices' => AwsFixtures::denied('DescribeServices')]);

    $this->get('/ops/self/nodes')->assertOk()->assertSee(['Not permitted', 'ecs:DescribeServices']);

    expect(collect($aws->sent)->pluck('name')->unique()->values()->all())->toBe(['DescribeServices']);
});

it('renders the not-configured state and sends no AWS request with no app', function (): void {
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => []]);
    $router = $this->routeAws(IsolationFixtures::routes());
    Filament::setCurrentPanel('ops');

    $this->get('/ops/self/nodes')->assertOk()->assertSee(['Unavailable', 'No AWS app is configured (ops.aws.apps).']);

    Livewire::test(Nodes::class)
        ->call('loadHealth')
        ->call('loadHistory')
        ->call('refreshHealth')
        ->assertSee('No AWS app is configured');

    expect($router->sent)->toBe([]);
});

it('shows the other app when ops.console.app selects it, and never its sibling\'s cluster in any request', function (): void {
    config()->set('ops.console.app', 'shop');
    $router = $this->routeAws(IsolationFixtures::routes());
    Filament::setCurrentPanel('ops');

    $this->get('/ops/self/nodes')->assertOk()->assertSee(['Web', 'shop-web', 'Worker', 'shop-worker'])->assertDontSee('rhoaws');

    Livewire::test(Nodes::class)
        ->call('loadHealth')
        ->call('loadHistory')
        ->assertSee('shop-web')
        ->assertDontSee('rhoaws');

    expect($router->calls('DescribeServices'))->not->toBe([])
        ->and(array_unique(array_column($router->calls('DescribeServices'), 'cluster')))->toBe(['shop']);

    foreach ($router->sent as $sent) {
        foreach (IsolationFixtures::strings($sent['args']) as $value) {
            expect($value)->not->toContain('rhoaws');
        }
    }
});

it('is the first page in the menu and where the console lands', function (): void {
    expect(array_search(Nodes::class, ConsolePanelProvider::Pages, true))->toBe(1)
        ->and(array_search(Nodes::class, ConsolePanelProvider::Pages, true))
        ->toBeLessThan(array_search(Audit::class, ConsolePanelProvider::Pages, true));

    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));
});
