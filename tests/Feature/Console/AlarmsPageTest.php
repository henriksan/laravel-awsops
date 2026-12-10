<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use LaravelAwsOps\Alarms\CloudWatchAlarms;
use LaravelAwsOps\Filament\Pages\Alarms;
use LaravelAwsOps\Tests\Support\AlarmFixtures;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

// The page half of the platform module's AlarmsTest, on the current app. The
// module's banner and bell are not ported (no contract lists operators).

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

it('lists the app\'s alarms by state with console links in the app\'s region', function (): void {
    $this->useAwsConfig([...AwsAppsFixture::twoApps(), 'region' => 'eu-west-1']);
    $aws = $this->routeAws([
        'DescribeAlarms' => fn (array $args): array => [
            'MetricAlarms' => $args['AlarmNamePrefix'] === 'rhoaws-ops-'
                ? [AlarmFixtures::metricAlarm('rhoaws-ops-redis-memory', 'OK'), AlarmFixtures::metricAlarm('rhoaws-ops-aurora-cpu', 'ALARM')]
                : [AlarmFixtures::metricAlarm($args['AlarmNamePrefix'].'other', 'ALARM')],
            'CompositeAlarms' => [['AlarmName' => 'rhoaws-ops-composite', 'StateValue' => 'INSUFFICIENT_DATA', 'AlarmRule' => 'ALARM(a) OR ALARM(b)']],
        ],
        'DescribeAlarmHistory' => ['AlarmHistoryItems' => []],
    ]);

    $page = Livewire::test(Alarms::class)->assertSee('Loading alarms');

    // Nothing is read before the page asks after its first paint.
    expect($aws->sent)->toBe([]);

    $page->call('load')
        ->assertSeeInOrder(['In alarm', 'rhoaws-ops-aurora-cpu', 'Insufficient data', 'rhoaws-ops-composite', 'OK', 'rhoaws-ops-redis-memory'])
        ->assertSee('AWS/ElastiCache DatabaseMemoryUsagePercentage Average &gt; 80', false)
        ->assertSee('https://eu-west-1.console.aws.amazon.com/cloudwatch/home?region=eu-west-1#alarmsV2:alarm/rhoaws-ops-aurora-cpu', false)
        ->assertDontSee('shop-ops-');

    expect(array_column($aws->calls('DescribeAlarms'), 'AlarmNamePrefix'))->toBe(['rhoaws-ops-'])
        ->and(collect($aws->sent)->pluck('endpoint')->unique()->values()->all())->toBe(['monitoring']);
});

it('shows the 24 h history filtered to the app\'s prefixes', function (): void {
    config()->set('ops.console.app', 'shop');
    $this->travelTo(CarbonImmutable::parse('2026-11-26T12:00:00Z'));
    $aws = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeAlarms' => ['MetricAlarms' => [], 'CompositeAlarms' => []],
        'DescribeAlarmHistory' => ['AlarmHistoryItems' => [
            AlarmFixtures::historyItem('shop-db-cpu', '2026-11-26T11:30:00Z', 'ALARM', 'OK', 'Alarm updated from ALARM to OK'),
            AlarmFixtures::historyItem('rhoaws-ops-ecs-cpu', '2026-11-26T11:00:00Z', 'OK', 'ALARM', 'Alarm updated from OK to ALARM'),
            AlarmFixtures::historyItem('shop-ops-web-5xx', '2026-11-26T10:00:00Z', 'OK', 'ALARM', 'Alarm updated from OK to ALARM'),
        ]],
    ]);

    Livewire::test(Alarms::class)
        ->call('load')
        ->assertSee('State changes (last 24 h)')
        ->assertSeeInOrder(['2026-11-26 11:30:00', 'shop-db-cpu', '2026-11-26 10:00:00', 'shop-ops-web-5xx'])
        ->assertDontSee('rhoaws-ops-ecs-cpu');

    expect(array_column($aws->calls('DescribeAlarms'), 'AlarmNamePrefix'))->toBe(['shop-ops-', 'shop-db-'])
        ->and($aws->calls('DescribeAlarmHistory')[0]['StartDate']->format(DATE_ATOM))->toBe('2026-11-25T12:00:00+00:00');
});

it('says no prefixes are configured without calling DescribeAlarms', function (): void {
    $config = AwsAppsFixture::twoApps();
    $config['apps']['platform']['alarm_prefixes'] = [];
    $this->useAwsConfig($config);
    $aws = $this->routeAws([]);

    Livewire::test(Alarms::class)
        ->call('load')
        ->assertSee(CloudWatchAlarms::NoPrefixes);

    expect($aws->sent)->toBe([]);
});
