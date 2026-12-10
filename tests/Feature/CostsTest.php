<?php

declare(strict_types=1);

use Aws\Command;
use Aws\Exception\AwsException;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use LaravelAwsOps\Costs\CostExplorer;
use LaravelAwsOps\Costs\CostReport;
use LaravelAwsOps\Costs\MonthlyCosts;
use LaravelAwsOps\Costs\Usd;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\CostFixtures;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $this->useTwoAwsApps();
});

it('asks Cost Explorer for the month, the forecast, last month and the days', function (): void {
    $router = $this->routeAws(CostFixtures::routes());

    (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now());

    expect($router->calls('GetCostAndUsage'))->toHaveCount(3)
        ->and($router->calls('GetCostAndUsage')[0])->toBe([
            'TimePeriod' => ['Start' => '2026-11-01', 'End' => '2026-11-11'],
            'Granularity' => 'MONTHLY',
            'Metrics' => ['UnblendedCost'],
            'GroupBy' => [['Type' => 'DIMENSION', 'Key' => 'SERVICE']],
        ])
        ->and($router->calls('GetCostForecast'))->toBe([[
            'TimePeriod' => ['Start' => '2026-11-10', 'End' => '2026-12-01'],
            'Metric' => 'UNBLENDED_COST',
            'Granularity' => 'MONTHLY',
        ]]);
});

it('computes month to date, the forecast, the linear estimates and last month exactly', function (): void {
    $this->routeAws(CostFixtures::routes());

    $report = (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now())->report;

    expect($report)->not->toBeNull()
        ->and((string) $report->monthToDate)->toBe('30.624556')
        ->and($report->estimateIsForecast)->toBeTrue()
        ->and((string) $report->estimatedMonth)->toBe('90.624556')
        ->and((string) $report->lastMonth)->toBe('98.435')
        ->and((string) $report->changeFromLastMonth())->toBe('-7.810444')
        ->and($report->daysInMonth)->toBe(30)
        ->and($report->daysElapsed)->toBe(10);

    $rows = collect($report->services)->keyBy('service');

    expect($rows->keys()->all())->toBe(['Amazon Relational Database Service', 'Amazon Elastic Container Service', 'AmazonCloudWatch', CostReport::OtherLabel])
        ->and($rows['Amazon Elastic Container Service']->estimatedMonth->compareTo(BigDecimal::of('30.370368')))->toBe(0)
        ->and((string) $rows['Amazon Elastic Container Service']->change()->strippedOfTrailingZeros())->toBe('5.370368')
        ->and((string) $rows['Amazon Elastic Container Service']->changePercent())->toBe('21.5')
        ->and((string) $rows['Amazon Relational Database Service']->changePercent())->toBe('-12.3')
        ->and((string) $rows['AmazonCloudWatch']->monthToDate)->toBe('0')
        ->and((string) $rows['AmazonCloudWatch']->change()->strippedOfTrailingZeros())->toBe('-3.333')
        ->and((string) $rows[CostReport::OtherLabel]->monthToDate)->toBe('0.0011')
        ->and((string) $rows[CostReport::OtherLabel]->estimatedMonth->strippedOfTrailingZeros())->toBe('0.0033')
        ->and((string) $rows[CostReport::OtherLabel]->lastMonth)->toBe('0.002')
        ->and((string) $report->totals->estimatedMonth->strippedOfTrailingZeros())->toBe('91.873668');
});

it('formats amounts exactly, with separators and signs', function (): void {
    expect(Usd::format(BigDecimal::of('1234567.005')))->toBe('$1,234,567.01')
        ->and(Usd::format(BigDecimal::of('-0.004')))->toBe('$0.00')
        ->and(Usd::format(BigDecimal::of('-12.5'), signed: true))->toBe('−$12.50')
        ->and(Usd::format(BigDecimal::of('999.999'), signed: true))->toBe('+$1,000.00')
        ->and(Usd::format(null))->toBe('—');
});

it('falls back to the linear projection when Cost Explorer has no forecast', function (): void {
    $this->routeAws(CostFixtures::routes(forecast: AwsFixtures::error('GetCostForecast', 'DataUnavailableException')));

    $snapshot = (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now());
    $report = $snapshot->report;

    expect($report)->not->toBeNull()
        ->and($report->estimateIsForecast)->toBeFalse()
        ->and($report->forecastRemainder)->toBeNull()
        ->and((string) $report->estimatedMonth->strippedOfTrailingZeros())->toBe('91.873668')
        ->and($snapshot->forecast?->outcome->state)->toBe(ReadState::Unavailable)
        ->and($snapshot->forecast?->outcome->message)->toContain('DataUnavailableException');
});

it('reads Cost Explorer once and serves later reads from the cache', function (): void {
    $router = $this->routeAws(CostFixtures::routes());
    $costs = new MonthlyCosts(new CostExplorer($this->awsClients('platform')));

    $costs->read(CarbonImmutable::now());
    expect($router->sent)->toHaveCount(4);

    $this->travel(2)->hours();
    $snapshot = $costs->read(CarbonImmutable::now());

    expect($router->sent)->toHaveCount(4)
        ->and($snapshot->dataAsOf()->toIso8601String())->toBe('2026-11-10T12:00:00+00:00');

    $this->travel(CostExplorer::cacheSeconds())->seconds();
    $costs->read(CarbonImmutable::now());

    expect($router->sent)->toHaveCount(8);
});

it('reads past the cache when asked for a fresh read', function (): void {
    $router = $this->routeAws(CostFixtures::routes());
    $costs = new MonthlyCosts(new CostExplorer($this->awsClients('platform')));

    $costs->read(CarbonImmutable::now());
    $costs->read(CarbonImmutable::now(), fresh: true);

    expect($router->sent)->toHaveCount(8);
});

it('skips the other queries and caches the refusal while Cost Explorer is not permitted', function (): void {
    $router = $this->routeAws(CostFixtures::routes(costAndUsage: AwsFixtures::denied('GetCostAndUsage')));
    $costs = new MonthlyCosts(new CostExplorer($this->awsClients('platform')));

    $snapshot = $costs->read(CarbonImmutable::now());

    expect($snapshot->monthToDate->outcome->state)->toBe(ReadState::NotPermitted)
        ->and($snapshot->monthToDate->outcome->message)->toContain('ce:GetCostAndUsage')
        ->and($snapshot->forecast)->toBeNull()
        ->and($snapshot->lastMonth)->toBeNull()
        ->and($snapshot->daily)->toBeNull()
        ->and($snapshot->report)->toBeNull();

    $costs->read(CarbonImmutable::now());
    expect($router->sent)->toHaveCount(1);

    $this->travel(CostExplorer::refreshSeconds())->seconds();
    $costs->read(CarbonImmutable::now());
    expect($router->sent)->toHaveCount(2);
});

it('says so when Cost Explorer is not enabled for the account', function (): void {
    $this->routeAws(CostFixtures::routes(costAndUsage: new AwsException('not enabled', new Command('GetCostAndUsage'), [
        'code' => 'AccessDeniedException',
        'message' => 'User not enabled for cost explorer access',
        'response' => new Response(400),
    ])));

    $snapshot = (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now());

    expect($snapshot->monthToDate->outcome->state)->toBe(ReadState::Unavailable)
        ->and($snapshot->monthToDate->outcome->message)->toBe(CostExplorer::NotEnabledMessage);
});

it('follows every page of a paginated result', function (): void {
    $router = $this->routeAws([
        'GetCostAndUsage' => fn (array $args): array => match ($args['NextPageToken'] ?? null) {
            null => CostFixtures::groups('2026-11-01', '2026-11-11', ['Amazon S3' => '1.5']) + ['NextPageToken' => 'page-2'],
            'page-2' => CostFixtures::groups('2026-11-01', '2026-11-11', ['Amazon S3' => '0.25', 'AWS Lambda' => '2']),
        },
    ]);

    $read = (new CostExplorer($this->awsClients('platform')))->costByService(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-11'));

    expect($read->outcome->data)->toBe(['Amazon S3' => '1.75', 'AWS Lambda' => '2'])
        ->and($router->calls('GetCostAndUsage'))->toHaveCount(2);
});

it('filters by the app\'s cost tags', function (): void {
    $filters = [];
    $router = $this->routeAws(CostFixtures::routes(inspect: function (array $args) use (&$filters): void {
        $filters[] = $args['Filter'] ?? null;
    }) + ['AssumeRole' => AwsFixtures::assumedRole()]);

    (new MonthlyCosts(new CostExplorer($this->awsClients('shop'))))->read(CarbonImmutable::now());

    expect($router->calls('GetCostAndUsage'))->toHaveCount(3)
        ->and($router->calls('GetCostForecast'))->toHaveCount(1)
        ->and($filters)->toHaveCount(4)
        ->and(array_unique($filters, SORT_REGULAR))->toBe([
            ['Tags' => ['Key' => 'Project', 'Values' => ['shop'], 'MatchOptions' => ['EQUALS']]],
        ]);
});

it('combines two cost tags with And', function (): void {
    $shop = AwsAppsFixture::shop();
    $shop['cost_filters'] = ['tags' => ['Project' => ['shop'], 'Env' => ['prod', 'stage']]];
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['platform' => AwsAppsFixture::platform(), 'shop' => $shop]]);

    $filters = [];
    $router = $this->routeAws(CostFixtures::routes(inspect: function (array $args) use (&$filters): void {
        $filters[] = $args['Filter'] ?? null;
    }) + ['AssumeRole' => AwsFixtures::assumedRole()]);

    (new MonthlyCosts(new CostExplorer($this->awsClients('shop'))))->read(CarbonImmutable::now());

    expect($router->calls('GetCostAndUsage'))->toHaveCount(3)
        ->and($router->calls('GetCostForecast'))->toHaveCount(1)
        ->and($filters)->toHaveCount(4)
        ->and(array_unique($filters, SORT_REGULAR))->toBe([
            ['And' => [
                ['Tags' => ['Key' => 'Project', 'Values' => ['shop'], 'MatchOptions' => ['EQUALS']]],
                ['Tags' => ['Key' => 'Env', 'Values' => ['prod', 'stage'], 'MatchOptions' => ['EQUALS']]],
            ]],
        ]);
});

it('caches per app and per filter', function (): void {
    $router = $this->routeAws(CostFixtures::routes() + ['AssumeRole' => AwsFixtures::assumedRole()]);
    $costExplorerRequests = fn ($router): int => count($router->calls('GetCostAndUsage')) + count($router->calls('GetCostForecast'));

    (new MonthlyCosts(new CostExplorer($this->awsClients('shop'))))->read(CarbonImmutable::now());
    (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now());

    expect($costExplorerRequests($router))->toBe(8)
        ->and(array_map(fn (array $args): ?array => $args['Filter'] ?? null, $router->calls('GetCostForecast')))->toBe([
            ['Tags' => ['Key' => 'Project', 'Values' => ['shop'], 'MatchOptions' => ['EQUALS']]],
            null,
        ]);

    // Both entries are kept: neither app reads again.
    (new MonthlyCosts(new CostExplorer($this->awsClients('shop'))))->read(CarbonImmutable::now());
    (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now());

    expect($costExplorerRequests($router))->toBe(8);

    $shop = AwsAppsFixture::shop();
    $shop['cost_filters'] = ['tags' => ['Project' => ['shop-v2']]];
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['platform' => AwsAppsFixture::platform(), 'shop' => $shop]]);
    $retagged = $this->routeAws(CostFixtures::routes() + ['AssumeRole' => AwsFixtures::assumedRole()]);

    (new MonthlyCosts(new CostExplorer($this->awsClients('shop'))))->read(CarbonImmutable::now());

    expect($costExplorerRequests($retagged))->toBe(4)
        ->and($retagged->calls('GetCostForecast')[0]['Filter'])->toBe(['Tags' => ['Key' => 'Project', 'Values' => ['shop-v2'], 'MatchOptions' => ['EQUALS']]]);
});

it('reads the cache settings from ops.costs', function (): void {
    expect(CostExplorer::cacheSeconds())->toBe(21600)
        ->and(CostExplorer::refreshSeconds())->toBe(600)
        ->and(CostExplorer::failureCacheSeconds())->toBe(600);

    config()->set('ops.costs.cache_hours', 0);
    config()->set('ops.costs.refresh_minutes', 0);

    expect(CostExplorer::cacheSeconds())->toBe(3600)
        ->and(CostExplorer::refreshSeconds())->toBe(60)
        ->and($this->freshOpsConfig()['costs'])->toBe(['cache_hours' => 6, 'refresh_minutes' => 10]);
});
