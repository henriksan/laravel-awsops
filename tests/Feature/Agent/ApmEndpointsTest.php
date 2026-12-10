<?php

declare(strict_types=1);

use LaravelAwsOps\Agent\ApmRedaction;
use LaravelAwsOps\Agent\AppApm;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Apm\BreakdownRead;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Apm\RequestsRead;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/*
 * The agent's APM endpoints over faked NightOwl reads: signed, scoped
 * (apm), answering exactly what AppApm answers, refusing bad input with a
 * fixed 422. Every URL's query is built with http_build_query, so the raw
 * query string the agent parses is the one the test signed.
 */

/** The APM boot config: this app's own NightOwl and environments. */
$apmConfig = [
    'ops.apm.connection' => 'nightowl',
    'ops.apm.write_connection' => null,
    'ops.apm.environments' => ['shop', 'shop-staging'],
];

/** An agent path with its query, built as the console builds it. */
$apmUrl = static fn (string $path, array $query = []): string => $path.($query === [] ? '' : '?'.http_build_query($query));

/**
 * Every APM read faked; the recorded calls, counted by $readCount.
 *
 * @return ArrayObject<string, ArrayObject<int, mixed>>
 */
$fakeApm = static function (): ArrayObject {
    $calls = new ArrayObject;
    $calls['overview'] = ApmFakes::overview();
    $calls['requests'] = ApmFakes::requests();
    $calls['issues'] = ApmFakes::issues();
    $calls['log'] = $log = new ArrayObject;
    $issues = app(IssuesRead::class);

    app()->instance(IssuesRead::class, new class($log, $issues) extends IssuesRead
    {
        public function __construct(private readonly ArrayObject $calls, private readonly IssuesRead $inner) {}

        public function issues(ApmScope $scope, ?string $status): ReadOutcome
        {
            $this->calls[] = ['issues', $status];

            return $this->inner->issues($scope, $status);
        }

        public function issue(ApmScope $scope, int $id): ReadOutcome
        {
            $this->calls[] = ['issue', $id];

            return $this->inner->issue($scope, $id);
        }
    });

    ApmFakes::breakdown('App\Jobs\Ship');
    $breakdown = app(BreakdownRead::class);

    app()->instance(BreakdownRead::class, new class($log, $breakdown) extends BreakdownRead
    {
        public function __construct(private readonly ArrayObject $calls, private readonly BreakdownRead $inner) {}

        public function read(ApmScope $scope, Breakdown $breakdown): ReadOutcome
        {
            $this->calls[] = ['breakdown', $breakdown->type];

            return $this->inner->read($scope, $breakdown);
        }
    });

    return $calls;
};

/** How many reads the fakes recorded. */
$readCount = static fn (ArrayObject $calls): int => count($calls['overview']) + count($calls['requests']) + count($calls['log']);

/** A RequestsRead faked with these routes and this timeline. */
$fakeRequestsRead = static function (array $routes = [], ?array $timeline = null): void {
    app()->instance(RequestsRead::class, new class($routes, $timeline) extends RequestsRead
    {
        public function __construct(private readonly array $routesData, private readonly ?array $timelineData) {}

        public function routes(ApmScope $scope): ReadOutcome
        {
            return ReadOutcome::ok($this->routesData);
        }

        public function route(ApmScope $scope, string $hash): ReadOutcome
        {
            return ReadOutcome::ok(null);
        }

        public function timeline(string $environment, string $trace): ReadOutcome
        {
            return ReadOutcome::ok($this->timelineData);
        }
    });
};

/** The eight APM GET paths, each with a query it accepts. */
$apmPaths = [
    'context' => ['v1/apm/context', []],
    'overview' => ['v1/apm/overview', ['environment' => 'shop-staging', 'range' => '7d']],
    'requests' => ['v1/apm/requests', ['range' => '6h', 'limit' => '1']],
    'route' => ['v1/apm/routes/'.md5('POST /api/orders'), ['environment' => 'shop']],
    'issues' => ['v1/apm/issues', ['status' => 'open', 'limit' => '10']],
    'issue' => ['v1/apm/issues/7', ['range' => '24h']],
    'timeline' => ['v1/apm/timeline/'.ApmFakes::Trace, ['environment' => 'shop']],
    'breakdown' => ['v1/apm/breakdown', ['type' => 'job']],
];

beforeEach(function () use ($apmConfig): void {
    $this->bootAgent(config: $apmConfig);
    $this->freezeTime();
});

it('answers each endpoint signed with AppApm\'s data for the same parameters', function (string $read) use ($apmPaths, $apmUrl, $fakeApm): void {
    $fakeApm();
    [$path, $query] = $apmPaths[$read];

    $response = $this->agentGet($apmUrl($path, $query));

    $apm = app(AppApm::class);
    $expected = match ($read) {
        'context' => $apm->context($query),
        'overview' => $apm->overview($query),
        'requests' => $apm->requests($query),
        'route' => $apm->route(md5('POST /api/orders'), $query),
        'issues' => $apm->issues($query),
        'issue' => $apm->issue('7', $query),
        'timeline' => $apm->timeline(ApmFakes::Trace, $query),
        'breakdown' => $apm->breakdown($query),
    };

    $response->assertOk()->assertJsonPath('state', 'ok');
    $this->assertAgentSigned($response);
    expect($expected->isOk())->toBeTrue()
        ->and($expected->data)->toBeArray()->not->toBe([])
        ->and($response->json('data'))->toBe(json_decode((string) json_encode($expected->data), true))
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
})->with(array_keys($apmPaths));

it('answers value null for an issue the fake does not have', function () use ($fakeApm): void {
    $fakeApm();

    $response = $this->agentGet('v1/apm/issues/8');

    $response->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['value' => null]]);
    $this->assertAgentSigned($response);
});

it('refuses bad input with 422, a fixed message and nothing read', function (string $path, array $query, string $message) use ($apmUrl, $fakeApm, $readCount): void {
    $calls = $fakeApm();

    $response = $this->agentGet($apmUrl($path, $query));

    $response->assertStatus(422)->assertExactJson(['state' => 'refused', 'message' => $message]);
    $this->assertAgentSigned($response);
    expect($readCount($calls))->toBe(0)
        ->and((string) $response->getContent())->not->toContain('marker-xyz');
})->with([
    'range 1y' => ['v1/apm/overview', ['range' => '1y'], 'Not a range: use 1h, 6h, 24h, 7d, 14d or 30d.'],
    'environment other' => ['v1/apm/overview', ['environment' => 'other-marker-xyz'], 'Not an APM environment of this app.'],
    'limit 201 on requests' => ['v1/apm/requests', ['limit' => '201'], 'The limit must be a whole number from 1 to 200.'],
    'limit 201 on issues' => ['v1/apm/issues', ['limit' => '201'], 'The limit must be a whole number from 1 to 200.'],
    'limit 201 on breakdown' => ['v1/apm/breakdown', ['type' => 'job', 'limit' => '201'], 'The limit must be a whole number from 1 to 200.'],
    'limit 0' => ['v1/apm/requests', ['limit' => '0'], 'The limit must be a whole number from 1 to 200.'],
    'type users' => ['v1/apm/breakdown', ['type' => 'users'], 'Not a breakdown: use job, command, scheduled_task, query, cache or outgoing_request.'],
    'status deleted' => ['v1/apm/issues', ['status' => 'deleted'], 'Not an issue status: use open, resolved, ignored or all.'],
    'offset 5' => ['v1/apm/requests', ['offset' => '5'], 'This endpoint takes only: environment, range, limit.'],
    'environment[]=shop' => ['v1/apm/overview', ['environment' => ['shop']], 'Each parameter must be a single value of 1 to 128 characters.'],
    'a parameter on context' => ['v1/apm/context', ['environment' => 'shop'], 'This endpoint takes no parameters.'],
    'range on the timeline' => ['v1/apm/timeline/'.ApmFakes::Trace, ['range' => '24h'], 'This endpoint takes only: environment.'],
]);

it('accepts limit 200, the cap, and answers 200 rows at most', function () use ($apmUrl, $fakeRequestsRead): void {
    $fakeRequestsRead(routes: array_map(static fn (int $n): array => ['hash' => md5((string) $n), 'route' => "GET /r{$n}", 'calls' => $n], range(1, 250)));

    $response = $this->agentGet($apmUrl('v1/apm/requests', ['limit' => '200']));

    $response->assertOk()->assertJsonPath('state', 'ok');
    expect($response->json('data'))->toHaveCount(200)
        ->and($response->json('data.199.route'))->toBe('GET /r200');
});

it('refuses a query string over 512 bytes with 422', function () use ($apmUrl, $fakeApm, $readCount): void {
    $calls = $fakeApm();

    $response = $this->agentGet($apmUrl('v1/apm/overview', ['environment' => str_repeat('a', 100), 'range' => str_repeat('b', 100), 'x' => str_repeat('c', 400)]));

    $response->assertStatus(422)->assertExactJson(['state' => 'refused', 'message' => 'The query string is too long.']);
    $this->assertAgentSigned($response);
    expect($readCount($calls))->toBe(0);
});

it('404s a malformed route hash, issue id or trace at the router and reads nothing', function (string $path) use ($fakeApm, $readCount): void {
    $calls = $fakeApm();

    $this->agentGet($path)->assertNotFound();

    expect($readCount($calls))->toBe(0);
})->with([
    'upper-case hash' => ['v1/apm/routes/'.strtoupper(md5('x'))],
    'short hash' => ['v1/apm/routes/abc123'],
    'issue id with letters' => ['v1/apm/issues/7x'],
    '19-digit issue id' => ['v1/apm/issues/'.str_repeat('9', 19)],
    'trace not a uuid' => ['v1/apm/timeline/not-a-uuid'],
]);

it('answers unavailable when this app has no NightOwl connection', function () use ($apmConfig): void {
    $this->bootAgent(config: [...$apmConfig, 'ops.apm.connection' => null]);

    $response = $this->agentGet('v1/apm/overview');

    $response->assertOk()->assertExactJson(['state' => 'unavailable', 'message' => NightOwlDatabase::NotConfigured]);
    $this->assertAgentSigned($response);
    $this->agentGet('v1/apm/context')->assertOk()->assertJsonPath('data.configured', false);
});

it('answers unavailable for an answer over the cap, and cuts a timeline instead', function () use ($fakeRequestsRead): void {
    config()->set('ops.apm.limits.response_bytes', 65536);
    $events = array_map(static fn (int $n): array => ['offset_ms' => (float) $n, 'type' => 'query', 'label' => str_repeat('q', 1900), 'detail' => null, 'duration_ms' => 1.0, 'level' => null], range(1, 100));
    $fakeRequestsRead(
        routes: array_map(static fn (int $n): array => ['hash' => md5((string) $n), 'route' => str_repeat('r', 2000), 'calls' => $n], range(1, 200)),
        timeline: ['request' => ['url' => '/a', 'phases' => []], 'events' => $events, 'truncated' => false],
    );

    $requests = $this->agentGet('v1/apm/requests');
    $timeline = $this->agentGet('v1/apm/timeline/'.ApmFakes::Trace);

    $requests->assertOk()->assertExactJson(['state' => 'unavailable', 'message' => app(ApmRedaction::class)->tooLarge()]);
    $timeline->assertOk()->assertJsonPath('state', 'ok')->assertJsonPath('data.truncated', true);
    $this->assertAgentSigned($timeline);
    expect(count($timeline->json('data.events')))->toBeLessThan(100)->toBeGreaterThan(0)
        ->and(strlen((string) $timeline->getContent()))->toBeLessThan(65536 + 100);
});

it('refuses every apm path to a key without apm, with no audit row', function (string $read) use ($apmPaths, $apmUrl, $fakeApm, $readCount, $apmConfig): void {
    $this->bootAgent(grants: ['read'], config: $apmConfig);
    $calls = $fakeApm();
    [$path, $query] = $apmPaths[$read];

    $response = $this->agentGet($apmUrl($path, $query));

    $response->assertForbidden()->assertJsonPath('state', 'refused');
    $this->assertAgentSigned($response);
    expect($readCount($calls))->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::AgentRefused->value)->count())->toBe(0);
})->with(array_keys($apmPaths));

it('parses the signed raw query string: an encoded space reaches the reader as a refusal, not a 401', function () use ($apmUrl, $fakeApm): void {
    $fakeApm();

    $url = $apmUrl('v1/apm/overview', ['environment' => 'shop staging']);

    expect($url)->toContain('environment=shop+staging');
    $this->agentGet($url)->assertStatus(422)->assertJsonPath('message', 'Not an APM environment of this app.');
    $this->agentGet($apmUrl('v1/apm/overview', ['environment' => 'shop-staging']))->assertOk()->assertJsonPath('state', 'ok');
});
