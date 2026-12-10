<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Alarms\Alarm;
use LaravelAwsOps\Alarms\AlarmHistoryItem;
use LaravelAwsOps\Alarms\AlarmState;
use LaravelAwsOps\Alarms\CloudWatchAlarms;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AlarmFixtures;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;

beforeEach(function (): void {
    $this->useTwoAwsApps();
});

it('lists the prefixed alarms with state, reason, metric, threshold and time, in alarm first', function (): void {
    $aws = $this->fakeAws(
        AwsFixtures::expect('DescribeAlarms', [
            'MetricAlarms' => [AlarmFixtures::metricAlarm('rhoaws-ops-redis-memory', 'OK'), AlarmFixtures::metricAlarm('rhoaws-ops-aurora-cpu', 'ALARM')],
            'CompositeAlarms' => [['AlarmName' => 'rhoaws-ops-composite', 'StateValue' => 'INSUFFICIENT_DATA', 'AlarmRule' => 'ALARM(a) OR ALARM(b)']],
            'NextToken' => 'page-2',
        ], fn (array $args) => expect($args)->toMatchArray(['AlarmNamePrefix' => 'rhoaws-ops-', 'AlarmTypes' => ['MetricAlarm', 'CompositeAlarm']])->not->toHaveKey('NextToken')),
        AwsFixtures::expect('DescribeAlarms', ['MetricAlarms' => [AlarmFixtures::metricAlarm('rhoaws-ops-alb-5xx', 'OK')]], fn (array $args) => expect($args['NextToken'])->toBe('page-2')),
    );

    $outcome = (new CloudWatchAlarms($this->awsClients()))->alarms();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->count())->toBe(0)
        ->and(array_map(fn (Alarm $alarm): string => $alarm->name, $outcome->data))->toBe(['rhoaws-ops-aurora-cpu', 'rhoaws-ops-composite', 'rhoaws-ops-alb-5xx', 'rhoaws-ops-redis-memory']);

    [$aurora, $composite] = $outcome->data;

    expect($aurora)
        ->state->toBe(AlarmState::Alarm)
        ->reason->toContain('greater than the threshold')
        ->metric->toBe('DatabaseMemoryUsagePercentage')
        ->threshold->toBe(80.0)
        ->and($aurora->updatedAt?->toIso8601String())->toBe('2026-11-26T11:40:00+00:00')
        ->and($aurora->condition())->toBe('AWS/ElastiCache DatabaseMemoryUsagePercentage Average > 80')
        ->and($composite->composite)->toBeTrue()
        ->and($composite->condition())->toBe('ALARM(a) OR ALARM(b)');
});

it('reads the last 24 h of state changes of the prefixed alarms only, newest first', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-26T12:00:00Z'));

    $this->fakeAws(AwsFixtures::expect('DescribeAlarmHistory', ['AlarmHistoryItems' => [
        AlarmFixtures::historyItem('rhoaws-ops-ecs-cpu', '2026-11-26T10:00:00Z', 'OK', 'ALARM', 'Alarm updated from OK to ALARM'),
        AlarmFixtures::historyItem('someone-elses-alarm', '2026-11-26T11:00:00Z', null, null, 'Alarm updated from OK to ALARM'),
        AlarmFixtures::historyItem('rhoaws-ops-ecs-cpu', '2026-11-26T11:30:00Z', 'ALARM', 'OK', 'Alarm updated from ALARM to OK'),
    ]], function (array $args): void {
        expect($args['HistoryItemType'])->toBe('StateUpdate')
            ->and($args['StartDate']->format(DATE_ATOM))->toBe('2026-11-25T12:00:00+00:00');
    }));

    $outcome = (new CloudWatchAlarms($this->awsClients()))->history();

    expect($outcome->isOk())->toBeTrue()
        ->and($outcome->data)->toHaveCount(2)
        ->and($outcome->data[0])
        ->from->toBe(AlarmState::Alarm)
        ->to->toBe(AlarmState::Ok)
        ->and($outcome->data[1]->from)->toBe(AlarmState::Ok)
        ->and($outcome->data[1]->to)->toBe(AlarmState::Alarm);
});

it('fails soft: "not permitted" when refused, "unavailable" otherwise', function (): void {
    $this->fakeAws(AwsFixtures::denied('DescribeAlarms'));

    $denied = (new CloudWatchAlarms($this->awsClients()))->alarms();

    expect($denied->state)->toBe(ReadState::NotPermitted)
        ->and($denied->message)->toContain('cloudwatch:DescribeAlarms');

    $this->fakeAws(AwsFixtures::error('DescribeAlarmHistory'));

    expect((new CloudWatchAlarms($this->awsClients()))->history()->state)->toBe(ReadState::Unavailable);
});

it('reads CloudWatch once per 30 s however often it is asked', function (): void {
    $aws = $this->fakeAws(AlarmFixtures::describeAlarms(['rhoaws-ops-aurora-cpu' => 'ALARM']));
    $alarms = new CloudWatchAlarms($this->awsClients());

    foreach (range(1, 3) as $tab) {
        $outcome = $alarms->cachedAlarms();

        expect($outcome->data[0]->state)->toBe(AlarmState::Alarm);
    }

    expect($aws->count())->toBe(0);

    $this->travel(CloudWatchAlarms::CacheSeconds + 1)->seconds();
    $this->fakeAws(AlarmFixtures::describeAlarms(['rhoaws-ops-aurora-cpu' => 'OK']));

    expect((new CloudWatchAlarms($this->awsClients()))->cachedAlarms()->data[0]->state)->toBe(AlarmState::Ok);
});

it('keeps a failed read for 30 s too', function (): void {
    $router = $this->routeAws(['DescribeAlarms' => AwsFixtures::denied('DescribeAlarms')]);
    $alarms = new CloudWatchAlarms($this->awsClients());

    expect($alarms->cachedAlarms()->state)->toBe(ReadState::NotPermitted)
        ->and($alarms->cachedAlarms()->state)->toBe(ReadState::NotPermitted)
        ->and($router->calls('DescribeAlarms'))->toHaveCount(1);
});

it('caches the history for 30 s', function (): void {
    $router = $this->routeAws(['DescribeAlarmHistory' => ['AlarmHistoryItems' => [
        AlarmFixtures::historyItem('rhoaws-ops-ecs-cpu', '2026-11-26T10:00:00Z', 'OK', 'ALARM'),
    ]]]);
    $alarms = new CloudWatchAlarms($this->awsClients());

    expect($alarms->cachedHistory()->data)->toHaveCount(1)
        ->and($alarms->cachedHistory()->data)->toHaveCount(1)
        ->and($router->calls('DescribeAlarmHistory'))->toHaveCount(1);
});

it("caches under the app's own key", function (): void {
    $this->routeAws(['DescribeAlarms' => ['MetricAlarms' => []]]);
    $clients = $this->awsClients();

    (new CloudWatchAlarms($clients))->cachedAlarms();

    expect(CloudWatchAlarms::cacheKey($clients->app))->toBe('ops:alarms:platform')
        ->and(CloudWatchAlarms::historyCacheKey($clients->app))->toBe('ops:alarm-history:platform')
        ->and(Cache::get('ops:alarms:platform'))->toBeInstanceOf(ReadOutcome::class)
        ->and(Cache::has('ops:alarms'))->toBeFalse();
});

it('reads every prefix, each paginated, and lists an alarm once', function (): void {
    $router = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeAlarms' => fn (array $args): array => match (true) {
            $args['AlarmNamePrefix'] === 'shop-ops-' && ! isset($args['NextToken']) => ['MetricAlarms' => [AlarmFixtures::metricAlarm('shop-ops-cpu', 'OK')], 'NextToken' => 'ops-2'],
            $args['AlarmNamePrefix'] === 'shop-ops-' => ['MetricAlarms' => [AlarmFixtures::metricAlarm('shop-ops-memory', 'ALARM')]],
            default => ['MetricAlarms' => [AlarmFixtures::metricAlarm('shop-db-cpu', 'OK')]],
        },
    ]);

    $outcome = (new CloudWatchAlarms($this->awsClients('shop')))->alarms();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and(array_map(fn (array $args): array => [$args['AlarmNamePrefix'], $args['NextToken'] ?? null], $router->calls('DescribeAlarms')))
        ->toBe([['shop-ops-', null], ['shop-ops-', 'ops-2'], ['shop-db-', null]])
        ->and(array_values(array_unique(array_column($router->calls('DescribeAlarms'), 'AlarmNamePrefix'))))->toBe(['shop-ops-', 'shop-db-'])
        ->and(array_map(fn (Alarm $alarm): string => $alarm->name, $outcome->data))->toBe(['shop-ops-memory', 'shop-db-cpu', 'shop-ops-cpu']);
});

it('lists an alarm matched by overlapping prefixes once', function (): void {
    $shop = AwsAppsFixture::shop();
    $shop['alarm_prefixes'] = ['shop-', 'shop-db-'];
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['shop' => $shop]]);

    $router = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeAlarms' => fn (array $args): array => ['MetricAlarms' => $args['AlarmNamePrefix'] === 'shop-'
            ? [AlarmFixtures::metricAlarm('shop-web-5xx', 'OK'), AlarmFixtures::metricAlarm('shop-db-x', 'OK')]
            : [AlarmFixtures::metricAlarm('shop-db-x', 'OK')]],
    ]);

    $outcome = (new CloudWatchAlarms($this->awsClients('shop')))->alarms();

    expect(array_column($router->calls('DescribeAlarms'), 'AlarmNamePrefix'))->toBe(['shop-', 'shop-db-'])
        ->and(array_map(fn (Alarm $alarm): string => $alarm->name, $outcome->data))->toBe(['shop-db-x', 'shop-web-5xx']);
});

it('stops after MaxPages per prefix', function (): void {
    $router = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeAlarms' => fn (array $args): array => ['MetricAlarms' => [], 'NextToken' => 'more'],
    ]);

    $outcome = (new CloudWatchAlarms($this->awsClients('shop')))->alarms();
    $prefixes = array_column($router->calls('DescribeAlarms'), 'AlarmNamePrefix');

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($prefixes)->toHaveCount(2 * CloudWatchAlarms::MaxPages)
        ->and(array_count_values($prefixes))->toBe(['shop-ops-' => 5, 'shop-db-' => 5]);
});

it("keeps the history of any of the app's prefixes", function (): void {
    $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeAlarmHistory' => ['AlarmHistoryItems' => [
            AlarmFixtures::historyItem('shop-ops-a', '2026-11-26T10:00:00Z', 'OK', 'ALARM'),
            AlarmFixtures::historyItem('shop-db-b', '2026-11-26T11:00:00Z', 'OK', 'ALARM'),
            AlarmFixtures::historyItem('rhoaws-ops-x', '2026-11-26T11:30:00Z', 'OK', 'ALARM'),
            AlarmFixtures::historyItem('other', '2026-11-26T11:45:00Z', 'OK', 'ALARM'),
        ]],
    ]);

    $outcome = (new CloudWatchAlarms($this->awsClients('shop')))->history();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and(array_map(fn (AlarmHistoryItem $item): string => $item->alarmName, $outcome->data))->toBe(['shop-db-b', 'shop-ops-a']);
});

it('reads no alarms without prefixes', function (): void {
    $platform = AwsAppsFixture::platform();
    unset($platform['alarm_prefixes']);
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['platform' => $platform]]);
    $router = $this->routeAws([]);

    $alarms = new CloudWatchAlarms($this->awsClients('platform'));

    foreach ([$alarms->alarms(), $alarms->history(), $alarms->cachedAlarms(), $alarms->cachedHistory()] as $outcome) {
        expect($outcome->state)->toBe(ReadState::Unavailable)
            ->and($outcome->message)->toBe(CloudWatchAlarms::NoPrefixes);
    }

    expect($router->sent)->toBe([]);
});

it("links to the alarm in the app's region", function (): void {
    $this->routeAws([]);

    expect((new CloudWatchAlarms($this->awsClients('shop')))->consoleUrl('shop-ops-a b'))
        ->toBe('https://eu-central-1.console.aws.amazon.com/cloudwatch/home?region=eu-central-1#alarmsV2:alarm/shop-ops-a%20b');
});

it('labels states', function (string $value, string $label, string $color): void {
    $state = AlarmState::from($value);

    expect($state->label())->toBe($label)
        ->and($state->color())->toBe($color);
})->with([
    'alarm' => ['ALARM', 'In alarm', 'danger'],
    'insufficient data' => ['INSUFFICIENT_DATA', 'Insufficient data', 'gray'],
    'ok' => ['OK', 'OK', 'success'],
]);
