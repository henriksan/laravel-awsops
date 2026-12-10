<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Result;
use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Fleet\RegistryAwsMapping;
use LaravelAwsOps\Logs\InsightsRows;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Logs\LogsInsights;
use LaravelAwsOps\Logs\QueryTemplate;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\LogFixtures;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-24 12:00:00');
    $this->useTwoAwsApps();
});

it('queries the service\'s log group over the range with the template, and redacts the lines', function (): void {
    $aws = $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-1'], function (array $args): void {
            expect($args['logGroupNames'])->toBe(['/ecs/rhoaws-platform'])
                ->and($args['startTime'])->toBe(CarbonImmutable::parse('2026-11-24 11:00:00')->getTimestamp())
                ->and($args['endTime'])->toBe(CarbonImmutable::parse('2026-11-24 12:00:00')->getTimestamp())
                ->and($args['limit'])->toBe(1000)
                ->and($args['queryString'])->toContain(QueryTemplate::Errors->filterStage());
        }),
        AwsFixtures::expect('GetQueryResults', ['status' => 'Running', 'results' => []], fn (array $args) => expect($args['queryId'])->toBe('q-1')),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults([
            ['2026-11-24 11:59:58.123', 'platform/platform/a3f9c1d2e4b5a6978877665544332211', 'production.ERROR: wallet failed {"token":"tok-123456"}'],
        ])),
    );

    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, fn (int $microseconds) => null))->query('platform', QueryTemplate::Errors, CarbonImmutable::parse('2026-11-24 11:00:00'), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->count())->toBe(0)
        ->and($outcome->data->lines)->toHaveCount(1)
        ->and($outcome->data->lines[0]->message)->toBe('production.ERROR: wallet failed {"token":"[redacted]"}')
        ->and($outcome->data->lines[0]->taskId())->toBe('a3f9c1d2e4b5a6978877665544332211')
        ->and($outcome->data->lines[0]->timestamp->toDateTimeString())->toBe('2026-11-24 11:59:58');
});

it('caps the range at 24 hours and never queries the future', function (): void {
    $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-2'], function (array $args): void {
            expect($args['endTime'] - $args['startTime'])->toBe(24 * 3600)
                ->and($args['endTime'])->toBe(CarbonImmutable::now()->getTimestamp());
        }),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults([])),
    );

    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, fn (int $microseconds) => null))->query('rho', QueryTemplate::Recent, CarbonImmutable::now()->subDays(7), CarbonImmutable::now()->addHour());

    expect($outcome->data->from->toDateTimeString())->toBe('2026-11-23 12:00:00')
        ->and($outcome->data->to->toDateTimeString())->toBe('2026-11-24 12:00:00');
});

it('caps the rows at 1,000 even if more come back', function (): void {
    $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-3'], fn (array $args) => expect($args['limit'])->toBe(1000)->and($args['queryString'])->toEndWith('| limit 1000')),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults(array_fill(0, 1200, ['2026-11-24 11:00:00.000', 'rho/rho/x', 'line']))),
    );

    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, fn (int $microseconds) => null))->query('rho', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now(), limit: 5000);

    expect($outcome->data->lines)->toHaveCount(1000);
});

it('stops a query that runs too long and says the result is partial', function (): void {
    $slept = 0;
    $sleep = function (int $microseconds) use (&$slept): void {
        $slept += $microseconds;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMicroseconds($microseconds));
    };

    $replies = [AwsFixtures::expect('StartQuery', ['queryId' => 'q-4'])];

    for ($i = 0; $i < 40; $i++) {
        $replies[] = fn (CommandInterface $command): Result => match ($command->getName()) {
            'GetQueryResults' => new Result(LogFixtures::insightsResults([['2026-11-24 11:00:00.000', 'rho/rho/x', 'so far']], 'Running')),
            'StopQuery' => new Result(['success' => true]),
        };
    }

    $aws = $this->fakeAws(...$replies);

    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, $sleep))->query('rho', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($aws->getLastCommand()->getName())->toBe('StopQuery')
        ->and($outcome->data->status)->toBe('Timeout')
        ->and($outcome->data->isComplete())->toBeFalse()
        ->and($outcome->data->lines)->toHaveCount(1)
        ->and(intdiv($slept, 1_000_000))->toBeGreaterThanOrEqual(LogsInsights::MaxWaitSeconds - 2)->toBeLessThanOrEqual(LogsInsights::MaxWaitSeconds + 2);
});

it('shows "not permitted" when Logs Insights is refused', function (): void {
    $this->fakeAws(AwsFixtures::denied('StartQuery'));

    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, fn (int $microseconds) => null))->query('rho', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->message)->toContain('logs:StartQuery');
});

it('refuses an unknown service without calling AWS', function (): void {
    // No reply is queued: any AWS call fails the test.
    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, fn (int $microseconds) => null))->query('nope', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Unknown service nope.');
});

it('refuses a configured service without a log group', function (): void {
    // No reply is queued: any AWS call fails the test.
    $outcome = (new LogsInsights($this->awsClients('shop'), new LogRedactor, fn (int $microseconds) => null))->query('worker', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Unknown service worker.');
});

it('reads the log group of the app it was built for', function (): void {
    // shop reads through its role: STS answers first.
    $aws = $this->fakeAws(
        AwsFixtures::expect('AssumeRole', AwsFixtures::assumedRole()),
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-6'], fn (array $args) => expect($args['logGroupNames'])->toBe(['/ecs/shop'])),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults([['2026-11-24 11:00:00.000', 'web/web/x', 'shop line']])),
    );

    $outcome = (new LogsInsights($this->awsClients('shop'), new LogRedactor, fn (int $microseconds) => null))->query('web', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->count())->toBe(0)
        ->and($outcome->data->lines[0]->message)->toBe('shop line');
});

it('returns stats rows as field => value, unredacted', function (): void {
    $aws = $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-7'], function (array $args): void {
            expect($args['logGroupNames'])->toBe(['/aws/ecs/containerinsights/rhoaws/performance'])
                ->and($args['queryString'])->toBe('stats count(*)');
        }),
        AwsFixtures::expect('GetQueryResults', [
            'status' => 'Complete',
            'statistics' => ['recordsScanned' => 1234.0],
            'results' => [[['field' => 'TaskId', 'value' => 'a'], ['field' => 'token', 'value' => 'tok-1']]],
        ]),
    );

    $outcome = (new LogsInsights($this->awsClients(), new LogRedactor, fn (int $microseconds) => null))->statsRows('/aws/ecs/containerinsights/rhoaws/performance', 'stats count(*)', CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->count())->toBe(0)
        ->and($outcome->data)->toBeInstanceOf(InsightsRows::class)
        ->and($outcome->data->rows)->toBe([['TaskId' => 'a', 'token' => 'tok-1']])
        ->and($outcome->data->isComplete())->toBeTrue()
        ->and($outcome->data->recordsScanned)->toBe(1234.0);
});

it('queries a log-only source of a registry-built app', function (): void {
    $aws = $this->routeAws(['StartQuery' => ['queryId' => 'q-log'], 'GetQueryResults' => LogFixtures::insightsResults([])]);
    $thin = RegistryAwsMapping::awsApp((new OpsApp)->forceFill(['key' => 'portal', 'aws_log_groups' => ['/ecs/web', '/ecs/worker']]), app(AwsApps::class));

    $outcome = (new LogsInsights(app(AwsResolver::class)->forAwsApp($thin), new LogRedactor, fn (int $microseconds) => null))->query('log:2', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->calls('StartQuery'))->toHaveCount(1)
        ->and($aws->calls('StartQuery')[0]['logGroupNames'])->toBe(['/ecs/worker']);
});

it('does not treat a registered service without a log group as a source', function (): void {
    $aws = $this->routeAws([]);
    $thin = RegistryAwsMapping::awsApp((new OpsApp)->forceFill(['key' => 'portal', 'aws_services' => ['web']]), app(AwsApps::class));

    $outcome = (new LogsInsights(app(AwsResolver::class)->forAwsApp($thin), new LogRedactor, fn (int $microseconds) => null))->query('web', QueryTemplate::Recent, CarbonImmutable::now()->subHour(), CarbonImmutable::now());

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Unknown service web.')
        ->and($aws->calls('StartQuery'))->toBe([]);
});
