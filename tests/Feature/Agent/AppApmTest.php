<?php

declare(strict_types=1);

use LaravelAwsOps\Agent\ApmRedaction;
use LaravelAwsOps\Agent\ApmRequestRefused;
use LaravelAwsOps\Agent\AppApm;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Apm\BreakdownRead;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\RequestsRead;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\ApmFakes;

// The agent's APM reader over faked NightOwl reads: allow-listed
// parameters against this app's own config, slicing, redaction and caps.

beforeEach(function (): void {
    config([
        'ops.apm.connection' => 'nightowl',
        'ops.apm.write_connection' => null,
        'ops.apm.environments' => ['shop', 'shop-staging'],
        'ops.apm.redact' => ['headers' => [], 'fields' => []],
        'ops.apm.limits' => ['text' => 2000, 'stack_trace' => 32768, 'response_bytes' => 1048576],
    ]);
});

/** Every read faked; returns what each records. */
$fakeEveryApmRead = static function (int $rows = 1): ArrayObject {
    $calls = new ArrayObject;
    $calls['overview'] = ApmFakes::overview();
    $calls['requests'] = ApmFakes::requests();
    $calls['log'] = $log = new ArrayObject;

    app()->instance(IssuesRead::class, new class($log, $rows) extends IssuesRead
    {
        public function __construct(private readonly ArrayObject $calls, private readonly int $rows) {}

        public function issues(ApmScope $scope, ?string $status): ReadOutcome
        {
            $this->calls[] = ['issues', $scope->environment, $status];

            return ReadOutcome::ok(array_map(static fn (int $id): array => ['id' => $id, 'type' => 'exception', 'status' => 'open', 'message' => 'Insufficient funds'], range(1, $this->rows)));
        }

        public function issue(ApmScope $scope, int $id): ReadOutcome
        {
            $this->calls[] = ['issue', $id];

            return ReadOutcome::ok(null);
        }
    });

    app()->instance(BreakdownRead::class, new class($log, $rows) extends BreakdownRead
    {
        public function __construct(private readonly ArrayObject $calls, private readonly int $rows) {}

        public function read(ApmScope $scope, Breakdown $breakdown): ReadOutcome
        {
            $this->calls[] = ['breakdown', $breakdown->type];

            return ReadOutcome::ok([
                'series' => array_fill_keys($scope->buckets(), ['call_count' => 1]),
                'totals' => ['call_count' => 3 * $this->rows],
                'rows' => array_map(static fn (int $n): array => ['name' => "group {$n}", 'detail' => null, 'calls' => 3], range(1, $this->rows)),
            ]);
        }
    });

    return $calls;
};

/** A RequestsRead faked with the given routes and timeline, or throwing. */
$fakeRequestsRead = static function (?array $routes = null, ?array $timeline = null, bool $throws = false): void {
    app()->instance(RequestsRead::class, new class($routes, $timeline, $throws) extends RequestsRead
    {
        public function __construct(private readonly ?array $routesData, private readonly ?array $timelineData, private readonly bool $throws) {}

        public function routes(ApmScope $scope): ReadOutcome
        {
            if ($this->throws) {
                throw new RuntimeException('connection refused to host db.internal');
            }

            return ReadOutcome::ok($this->routesData ?? []);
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

/** Counts every recorded call. */
$apmCallCount = static function (ArrayObject $calls): int {
    return count($calls['overview']) + count($calls['requests']) + count($calls['log']);
};

it('reads the asked environment and range', function () use ($fakeEveryApmRead): void {
    $calls = $fakeEveryApmRead();

    $outcome = app(AppApm::class)->overview(['environment' => 'shop-staging', 'range' => '7d']);

    expect($outcome->isOk())->toBeTrue()
        ->and($calls['overview'][0]->environment)->toBe('shop-staging')
        ->and($calls['overview'][0]->range)->toBe(ApmRange::Week);
});

it('reads the first environment over 24 hours without parameters', function () use ($fakeEveryApmRead): void {
    $calls = $fakeEveryApmRead();

    app(AppApm::class)->overview([]);

    expect($calls['overview'][0]->environment)->toBe('shop')
        ->and($calls['overview'][0]->range)->toBe(ApmRange::Day);
});

it('refuses a bad parameter with its fixed message and reads nothing', function (string $read, array $query, string $message) use ($fakeEveryApmRead, $apmCallCount): void {
    $calls = $fakeEveryApmRead();

    expect(fn () => app(AppApm::class)->{$read}($query))->toThrow(ApmRequestRefused::class, $message)
        ->and($apmCallCount($calls))->toBe(0);
})->with([
    'unknown environment' => ['overview', ['environment' => 'other'], 'Not an APM environment of this app.'],
    'range 1y' => ['overview', ['range' => '1y'], 'Not a range: use 1h, 6h, 24h, 7d, 14d or 30d.'],
    'status deleted' => ['issues', ['status' => 'deleted'], 'Not an issue status: use open, resolved, ignored or all.'],
    'type users' => ['breakdown', ['type' => 'users'], 'Not a breakdown: use job, command, scheduled_task, query, cache or outgoing_request.'],
    'no type' => ['breakdown', [], 'Not a breakdown: use job, command, scheduled_task, query, cache or outgoing_request.'],
    'limit 0' => ['requests', ['limit' => '0'], 'The limit must be a whole number from 1 to 200.'],
    'limit 201' => ['requests', ['limit' => '201'], 'The limit must be a whole number from 1 to 200.'],
    'limit -1' => ['issues', ['limit' => '-1'], 'The limit must be a whole number from 1 to 200.'],
    'limit abc' => ['breakdown', ['type' => 'job', 'limit' => 'abc'], 'The limit must be a whole number from 1 to 200.'],
    'unknown key offset' => ['requests', ['offset' => '10'], 'This endpoint takes only: environment, range, limit.'],
    'array value' => ['overview', ['environment' => ['shop']], 'Each parameter must be a single value of 1 to 128 characters.'],
    'empty value' => ['overview', ['range' => ''], 'Each parameter must be a single value of 1 to 128 characters.'],
    '129-character value' => ['overview', ['environment' => str_repeat('a', 129)], 'Each parameter must be a single value of 1 to 128 characters.'],
    '600-byte query' => ['overview', ['environment' => str_repeat('a', 100), 'range' => str_repeat('b', 100), 'x' => str_repeat('c', 400)], 'The query string is too long.'],
]);

it('refuses any parameter on context', function (): void {
    expect(fn () => app(AppApm::class)->context(['environment' => 'shop']))
        ->toThrow(ApmRequestRefused::class, 'This endpoint takes no parameters.');
});

it('never echoes refused input', function () use ($fakeEveryApmRead): void {
    $fakeEveryApmRead();

    try {
        app(AppApm::class)->overview(['environment' => 'evil<script>']);
    } catch (ApmRequestRefused $e) {
        expect($e->getMessage())->not->toContain('evil');
    }
});

it('slices requests, issues and breakdown rows to the limit, leaving totals and series whole', function () use ($fakeEveryApmRead, $fakeRequestsRead): void {
    $fakeEveryApmRead(rows: 3);
    $fakeRequestsRead(routes: [['hash' => md5('a'), 'route' => 'GET /a'], ['hash' => md5('b'), 'route' => 'GET /b'], ['hash' => md5('c'), 'route' => 'GET /c']]);
    $apm = app(AppApm::class);

    $requests = $apm->requests(['limit' => '1']);
    $issues = $apm->issues(['limit' => '1']);
    $breakdown = $apm->breakdown(['type' => 'job', 'limit' => '1']);
    $whole = $apm->breakdown(['type' => 'job']);

    expect($requests->data)->toHaveCount(1)->and($requests->data[0]['route'])->toBe('GET /a')
        ->and($issues->data)->toHaveCount(1)
        ->and($breakdown->data['rows'])->toHaveCount(1)
        ->and($breakdown->data['totals'])->toBe(['call_count' => 9])
        ->and($breakdown->data['series'])->toBe($whole->data['series'])
        ->and($whole->data['rows'])->toHaveCount(3);
});

it('passes the status filter, all meaning none', function () use ($fakeEveryApmRead): void {
    $calls = $fakeEveryApmRead();

    app(AppApm::class)->issues(['status' => 'resolved']);
    app(AppApm::class)->issues(['status' => 'all']);

    expect($calls['log'][0])->toBe(['issues', 'shop', 'resolved'])
        ->and($calls['log'][1])->toBe(['issues', 'shop', null]);
});

it('maps each breakdown type to its factory', function (string $type) use ($fakeEveryApmRead): void {
    $calls = $fakeEveryApmRead();

    expect(app(AppApm::class)->breakdown(['type' => $type])->isOk())->toBeTrue()
        ->and($calls['log'][0])->toBe(['breakdown', $type]);
})->with(Breakdown::Types);

it('passes null data through and answers null without reading for a malformed identifier', function () use ($fakeEveryApmRead, $fakeRequestsRead, $apmCallCount): void {
    $calls = $fakeEveryApmRead();
    $apm = app(AppApm::class);

    expect($apm->issue('8', [])->data)->toBeNull()
        ->and($apmCallCount($calls))->toBe(1);

    $before = $apmCallCount($calls);
    $malformed = [
        $apm->route('../etc', []),
        $apm->route(strtoupper(md5('x')), []),
        $apm->issue('7 OR 1=1', []),
        $apm->issue(str_repeat('9', 19), []),
        $apm->timeline('not-a-uuid', []),
    ];

    foreach ($malformed as $outcome) {
        expect($outcome->isOk())->toBeTrue()->and($outcome->data)->toBeNull();
    }

    expect($apmCallCount($calls))->toBe($before);

    $fakeRequestsRead();
    expect($apm->route(md5('GET /missing'), [])->data)->toBeNull()
        ->and($apm->timeline(ApmFakes::Trace, [])->data)->toBeNull();
});

it('still checks parameters for a malformed identifier', function () use ($fakeEveryApmRead): void {
    $fakeEveryApmRead();

    expect(fn () => app(AppApm::class)->route('../etc', ['range' => '1y']))->toThrow(ApmRequestRefused::class)
        ->and(fn () => app(AppApm::class)->timeline('x', ['range' => '24h']))->toThrow(ApmRequestRefused::class, 'This endpoint takes only: environment.');
});

it('redacts the token in route and timeline urls', function () use ($fakeEveryApmRead): void {
    $fakeEveryApmRead();
    $apm = app(AppApm::class);

    $route = $apm->route(md5('POST /api/orders'), []);
    $timeline = $apm->timeline(ApmFakes::Trace, ['environment' => 'shop']);

    expect($route->data['recent'][0]['url'])->toBe('/api/orders?token=[redacted]')
        ->and($route->data['recent'][0]['trace'])->toBe(ApmFakes::Trace)
        ->and($timeline->data['request']['url'])->toBe('/api/orders?token=[redacted]')
        ->and(array_keys($timeline->data['request']['phases']))->toContain('After middleware');
});

it('answers unavailable when an answer is over limits.response_bytes', function () use ($fakeRequestsRead): void {
    config(['ops.apm.limits.response_bytes' => 65536]);
    $fakeRequestsRead(routes: array_map(static fn (int $n): array => ['hash' => md5((string) $n), 'route' => str_repeat('r', 2000), 'calls' => $n], range(1, 200)));

    $outcome = app(AppApm::class)->requests([]);

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe(app(ApmRedaction::class)->tooLarge())
        ->and($outcome->message)->toContain('64 KiB');
});

it('cuts a timeline over the cap to its earliest events', function () use ($fakeRequestsRead): void {
    config(['ops.apm.limits.response_bytes' => 65536]);
    $events = array_map(static fn (int $n): array => ['offset_ms' => (float) $n, 'type' => 'query', 'label' => str_repeat('q', 1900), 'detail' => null, 'duration_ms' => 1.0, 'level' => null], range(1, 100));
    $fakeRequestsRead(timeline: ['request' => ['url' => '/a', 'phases' => []], 'events' => $events, 'truncated' => false]);

    $outcome = app(AppApm::class)->timeline(ApmFakes::Trace, []);
    $offsets = array_column($outcome->data['events'], 'offset_ms');
    $sorted = $offsets;
    sort($sorted);

    expect($outcome->isOk())->toBeTrue()
        ->and($outcome->data['truncated'])->toBeTrue()
        ->and(count($outcome->data['events']))->toBeLessThan(100)->toBeGreaterThan(0)
        ->and($offsets)->toBe($sorted)->and($offsets[0])->toBe(1.0)
        ->and(app(ApmRedaction::class)->encodedSize($outcome->data))->toBeLessThanOrEqual(65536);
});

it('turns a read that throws into unavailable without its cause', function () use ($fakeRequestsRead): void {
    $fakeRequestsRead(throws: true);

    $outcome = app(AppApm::class)->requests([]);

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('The APM data could not be read.');
});

it('passes a read that is not ok through unchanged', function (): void {
    ApmFakes::overview(outcome: ReadOutcome::unavailable('APM is not configured (ops.apm.connection).'));

    expect(app(AppApm::class)->overview([])->message)->toBe('APM is not configured (ops.apm.connection).');
});

it('answers its context: environments, configured and issue status', function (): void {
    config(['ops.apm.connection' => null]);

    expect(app(AppApm::class)->context([])->data)->toBe(['environments' => ['shop', 'shop-staging'], 'configured' => false, 'issue_status' => false]);

    config(['ops.apm.connection' => 'nightowl', 'ops.apm.write_connection' => 'nightowl_write']);

    expect(app(AppApm::class)->context([])->data)->toBe(['environments' => ['shop', 'shop-staging'], 'configured' => true, 'issue_status' => true]);
});
