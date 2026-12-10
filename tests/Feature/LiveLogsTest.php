<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Logs\LiveTailCursor;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\LogFixtures;

beforeEach(function (): void {
    CarbonImmutable::setTestNow(LogFixtures::LiveNow);
    $this->useTwoAwsApps();
});

it('merges the lines of two groups and their streams in time order, with service and node', function (): void {
    $aws = $this->routeAws(['FilterLogEvents' => LogFixtures::filterReplies([
        '/ecs/rhoaws|rho/' => [LogFixtures::liveEvent('r1', 30, LogFixtures::RhoStream, 'rho first'), LogFixtures::liveEvent('r2', 10.5, LogFixtures::RhoStream, 'rho third')],
        '/ecs/rhoaws-platform|platform/' => [LogFixtures::liveEvent('p1', 20, LogFixtures::WebStream, 'web second')],
        '/ecs/rhoaws-platform|ops/' => [LogFixtures::liveEvent('o1', 5.25, LogFixtures::OpsStream, 'ops fourth')],
        '/ecs/rhoaws-portal|portal/' => [],
    ])]);

    $batch = (new LiveTail($this->awsClients(), new LogRedactor))->poll(['rho', 'platform', 'platform-ops', 'portal'], '', new LiveTailCursor);

    expect(array_map(fn ($line): string => $line->message, $batch->lines))->toBe(['rho first', 'web second', 'rho third', 'ops fourth'])
        ->and($batch->lines[1]->toArray())->toMatchArray(['label' => 'Platform', 'node' => 'b1b2b3b4', 'task' => 'b1b2b3b4b5b6b7b8b9b0b1b2b3b4b5b6', 'time' => '11:59:40.000'])
        ->and($batch->lines[2]->toArray()['time'])->toBe('11:59:49.500')
        ->and($batch->lines[3]->toArray()['label'])->toBe('Platform ops')
        ->and($batch->notices)->toBe([]);

    $calls = $aws->calls('FilterLogEvents');

    expect($calls)->toHaveCount(4)
        ->and($calls[0])->toBe([
            'logGroupName' => '/ecs/rhoaws',
            'logStreamNamePrefix' => 'rho/',
            'startTime' => CarbonImmutable::parse(LogFixtures::LiveNow)->getTimestampMs() - LiveTail::FirstWindowMillis,
            'limit' => LiveTail::PageLimit,
        ])
        ->and(array_column($calls, 'logStreamNamePrefix'))->toBe(['rho/', 'platform/', 'ops/', 'portal/']);
});

it('returns only new lines on the next poll: from the last seen time, deduped by event id', function (): void {
    $events = [
        '/ecs/rhoaws|rho/' => [LogFixtures::liveEvent('r1', 30, LogFixtures::RhoStream, 'one'), LogFixtures::liveEvent('r2', 10, LogFixtures::RhoStream, 'two')],
    ];
    $aws = $this->routeAws(['FilterLogEvents' => function (array $args) use (&$events): array {
        return LogFixtures::filterReplies($events)($args);
    }]);
    $tail = (new LiveTail($this->awsClients(), new LogRedactor));

    $first = $tail->poll(['rho'], '', new LiveTailCursor);

    CarbonImmutable::setTestNow(CarbonImmutable::parse(LogFixtures::LiveNow)->addSeconds(4));
    $events['/ecs/rhoaws|rho/'][] = LogFixtures::liveEvent('r3', 2, LogFixtures::RhoStream, 'three');
    // Arrives late: older than the newest line seen, within the re-read window.
    $events['/ecs/rhoaws|rho/'][] = LogFixtures::liveEvent('r4', 12, LogFixtures::RhoStream, 'four, late');

    $second = $tail->poll(['rho'], '', $first->cursor);
    $third = $tail->poll(['rho'], '', $second->cursor);

    expect(array_map(fn ($line): string => $line->message, $first->lines))->toBe(['one', 'two'])
        ->and(array_map(fn ($line): string => $line->message, $second->lines))->toBe(['four, late', 'three'])
        ->and($third->lines)->toBe([])
        ->and($aws->calls('FilterLogEvents')[1]['startTime'])->toBe(CarbonImmutable::parse(LogFixtures::LiveNow)->getTimestampMs() - 10_000 - LiveTail::LagMillis)
        ->and(array_keys($third->cursor->seen))->not->toContain('rho:r1');
});

it('asks only for the chosen services, with the free text as an escaped filter pattern', function (): void {
    $aws = $this->routeAws(['FilterLogEvents' => ['events' => []]]);

    (new LiveTail($this->awsClients(), new LogRedactor))->poll(['platform-ops'], 'say "hi" \\ [x]', new LiveTailCursor);

    expect($aws->calls('FilterLogEvents'))->toHaveCount(1)
        ->and($aws->calls('FilterLogEvents')[0])->toMatchArray(['logGroupName' => '/ecs/rhoaws-platform', 'logStreamNamePrefix' => 'ops/', 'filterPattern' => '"say \\"hi\\" \\\\ [x]"'])
        ->and(LiveTail::filterPattern("  \n "))->toBeNull()
        ->and(LiveTail::filterPattern("a\nb"))->toBe('"a b"')
        ->and(mb_strlen((string) LiveTail::filterPattern(str_repeat('x', 500))))->toBe(LiveTail::MaxPatternLength + 2);
});

it('leaves a source without a log group out', function (): void {
    $aws = AwsAppsFixture::twoApps();
    $aws['apps']['platform']['services']['portal']['log_group'] = null;
    $this->useAwsConfig($aws);

    expect(array_keys(LiveTail::sources($this->app->make(AwsApps::class)->get('platform'))))->toBe(['rho', 'platform', 'platform-ops']);
});

it('redacts the messages', function (): void {
    $this->routeAws(['FilterLogEvents' => ['events' => [LogFixtures::liveEvent('r1', 1, LogFixtures::RhoStream, 'wallet failed {"token":"tok-123456"} Authorization: Bearer abc.def')]]]);

    $message = (new LiveTail($this->awsClients(), new LogRedactor))->poll(['rho'], '', new LiveTailCursor)->lines[0]->message;

    expect($message)->not->toContain('tok-123456')->not->toContain('abc.def')->toContain('[redacted]');
});

it('shows the other services when one group is not permitted or unavailable', function (): void {
    $this->routeAws(['FilterLogEvents' => fn (array $args) => match ($args['logStreamNamePrefix']) {
        'rho/' => AwsFixtures::denied('FilterLogEvents'),
        'portal/' => AwsFixtures::error('FilterLogEvents', 'ResourceNotFoundException'),
        default => ['events' => [LogFixtures::liveEvent('p1', 1, LogFixtures::WebStream, 'still here')]],
    }]);

    $batch = (new LiveTail($this->awsClients(), new LogRedactor))->poll(['rho', 'platform', 'portal'], '', new LiveTailCursor);

    expect($batch->lines)->toHaveCount(1)
        ->and($batch->notices['rho'])->toContain('Not permitted')->toContain('logs:FilterLogEvents')
        ->and($batch->notices['portal'])->toContain('ResourceNotFoundException');
});

it('follows nextToken for at most MaxPages pages and says so', function (): void {
    $this->routeAws(['FilterLogEvents' => fn (array $args): array => ['events' => [LogFixtures::liveEvent('e'.($args['nextToken'] ?? '0'), 1, LogFixtures::RhoStream, 'x')], 'nextToken' => (string) ((int) ($args['nextToken'] ?? 0) + 1)]]);

    $batch = (new LiveTail($this->awsClients(), new LogRedactor))->poll(['rho'], '', new LiveTailCursor);

    expect($batch->lines)->toHaveCount(LiveTail::MaxPages)
        ->and($batch->notices['rho'])->toContain('busy');
});

it('reads the sources of the app it was built for', function (): void {
    $aws = $this->routeAws(['AssumeRole' => AwsFixtures::assumedRole(), 'FilterLogEvents' => ['events' => []]]);

    (new LiveTail($this->awsClients('shop'), new LogRedactor))->poll(['web', 'worker'], '', new LiveTailCursor);

    expect(array_keys(LiveTail::sources($this->app->make(AwsApps::class)->get('shop'))))->toBe(['web'])
        ->and($aws->calls('FilterLogEvents'))->toHaveCount(1)
        ->and($aws->calls('FilterLogEvents')[0])->toMatchArray(['logGroupName' => '/ecs/shop', 'logStreamNamePrefix' => 'web/']);
});

$withLogSource = static fn (): AwsApp => new AwsApp(
    id: 'portal',
    region: 'eu-central-1',
    roleArn: null,
    cluster: 'shop',
    services: ['web' => ['label' => 'Web', 'service' => 'web', 'container' => 'web', 'log_group' => '/ecs/web', 'stream_prefix' => 'web']],
    queues: [],
    redisGroups: [],
    auroraCluster: null,
    alarmPrefixes: [],
    costTags: [],
    logSources: ['log:1' => ['label' => '/ecs/x', 'log_group' => '/ecs/x', 'stream_prefix' => null]],
);

it('lists the service sources first, then the log sources', function () use ($withLogSource): void {
    expect(array_keys(LiveTail::sources($withLogSource())))->toBe(['web', 'log:1'])
        ->and(LiveTail::sources($withLogSource())['log:1'])->toBe(['label' => '/ecs/x', 'log_group' => '/ecs/x', 'stream_prefix' => null]);
});

it('polls a log-only source', function () use ($withLogSource): void {
    $aws = $this->routeAws(['FilterLogEvents' => ['events' => [LogFixtures::liveEvent('x1', 1, LogFixtures::RhoStream, 'from x')]]]);

    $batch = (new LiveTail(app(AwsResolver::class)->forAwsApp($withLogSource()), new LogRedactor))->poll(['log:1'], '', new LiveTailCursor);

    expect($aws->calls('FilterLogEvents'))->toHaveCount(1)
        ->and($aws->calls('FilterLogEvents')[0]['logGroupName'])->toBe('/ecs/x')
        ->and($batch->lines[0]->message)->toBe('from x')
        ->and($batch->lines[0]->toArray()['label'])->toBe('/ecs/x');
});
