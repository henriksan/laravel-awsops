<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\RequestsRead;
use LaravelAwsOps\Connections\AppConnections;
use LaravelAwsOps\Connections\CircuitBreaker;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Fleet\PreparedFleetCall;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\FakeMember;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet();
    config()->set('ops.fleet', ['timeout' => 2, 'read_retries' => 1, 'breaker' => ['failures' => 3, 'cooldown_seconds' => 30], 'cache_store' => null]);
    Cache::flush();
    config()->set('queue.failed', ['driver' => 'null']);
    app()->forgetInstance('queue.failer');

    $this->m = $this->member();
    $this->row = $this->registerApp($this->m, 'portal', ['read', 'act:queues', 'act:cache', 'act:artisan']);
    $this->portal = fn () => app(AppConnections::class)->for('portal');
});

$act = static fn (): OperatorAct => new OperatorAct('1', 'Ada Operator', 'totp', now()->getTimestamp(), 1);

/** The breaker's recorded failures for portal. */
$failures = static fn (): int => (int) (Cache::get('ops-fleet:breaker:portal')['failures'] ?? 0);

it('reads with ops.fleet.timeout as the connect and total timeout', function (): void {
    expect(($this->portal)()->health()->isOk())->toBeTrue()
        ->and($this->m->options[0]['timeout'])->toEqual(2)
        ->and($this->m->options[0]['connect_timeout'])->toEqual(2);

    config()->set('ops.fleet.timeout', 0.5);
    ($this->portal)()->health();

    expect($this->m->options[1]['timeout'])->toBe(0.5)
        ->and($this->m->options[1]['connect_timeout'])->toBe(0.5);
});

it('retries a read once on a connection failure, re-signed', function (): void {
    $this->m->failFirst = 1;

    $outcome = ($this->portal)()->queues();
    $inputs = Http::recorded()->map(static fn (array $pair): string => (string) ($pair[0]->header('Signature-Input')[0] ?? ''))->all();

    preg_match_all('/nonce="([^"]+)"/', implode("\n", $inputs), $nonces);

    expect($outcome->isOk())->toBeTrue()
        ->and($this->m->paths)->toBe(['/ops-agent/v1/queues', '/ops-agent/v1/queues'])
        ->and($nonces[1])->toHaveCount(2)
        ->and($nonces[1][0])->not->toBe($nonces[1][1]);
});

it('gives up after the retries and counts one failure', function () use ($failures): void {
    $this->m->unreachable = true;

    $outcome = ($this->portal)()->queues();

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Could not reach Portal within 2 s.')
        ->and($this->m->paths)->toHaveCount(2)
        ->and($failures())->toBe(1);
});

it('does not retry a signed refusal', function (): void {
    config()->set('ops.agent.scopes', ['apm']);

    $outcome = ($this->portal)()->queues();

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Portal does not let this console read this (its ops.agent.scopes).')
        ->and($this->m->paths)->toHaveCount(1);
});

it('never retries an act', function () use ($act): void {
    $this->m->unreachable = true;

    $result = ($this->portal)()->retryFailedJob('abc-1', $act());

    expect($result->state)->toBe('failed')
        ->and($result->message)->toBe("No answer from Portal within 2 s: the act may still have happened; check Portal's audit log.")
        ->and($this->m->paths)->toHaveCount(1);
});

it('opens the breaker after three failed reads and then lets exactly one probe through', function (): void {
    $this->m->unreachable = true;

    for ($i = 0; $i < 3; $i++) {
        ($this->portal)()->health();
    }

    $sent = count($this->m->paths);
    $fourth = ($this->portal)()->health();

    expect($sent)->toBe(6)
        ->and(count($this->m->paths))->toBe($sent)
        ->and($fourth->state)->toBe(ReadState::Unavailable)
        ->and($fourth->message)->toBe('Portal is not answering; the console tries again in 30 s.');

    $this->travel(30)->seconds();

    ($this->portal)()->health();
    ($this->portal)()->health();

    expect(count($this->m->paths))->toBe($sent + 1);
});

it('neither sends, retries nor counts a call FleetClient refuses', function () use ($failures): void {
    $this->row->update(['status' => AppStatus::Untrusted, 'untrusted_reason' => 'wrong key']);

    $outcome = ($this->portal)()->health();

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toContain('portal is untrusted')
        ->and($this->m->paths)->toBe([])
        ->and($failures())->toBe(0)
        ->and(app(CircuitBreaker::class)->allows('portal'))->toBeTrue();
});

it('marks the app untrusted on a wrong key without counting it', function () use ($failures): void {
    $this->m->rotateOwnKey();

    $outcome = ($this->portal)()->health();

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe("Portal's answer could not be trusted (wrong key).")
        ->and($this->m->paths)->toHaveCount(1)
        ->and($this->row->fresh()->status)->toBe(AppStatus::Untrusted)
        ->and($failures())->toBe(0);
});

it('maps not_permitted and unavailable answers with the agent message', function (): void {
    $key = KeyPair::generate();
    OpsApp::query()->create([
        'key' => 'canned',
        'name' => 'Canned',
        'base_url' => 'https://canned.test',
        'environment' => 'production',
        'agent_public_key' => $key->publicKeyBase64(),
        'agent_key_id' => $key->keyId(),
        'scopes' => ['read'],
        'status' => AppStatus::Trusted,
    ]);
    FakeMember::fake('canned.test', $key, static fn (ClientRequest $request): array => str_ends_with($request->url(), '/v1/cache')
        ? [['state' => 'not_permitted', 'message' => 'Redis refused INFO.'], 200]
        : [['state' => 'unavailable', 'message' => 'The queues could not be read.'], 200]);

    $canned = app(AppConnections::class)->for('canned');
    $cache = $canned->cache();
    $queues = $canned->queues();

    expect($cache->state)->toBe(ReadState::NotPermitted)
        ->and($cache->message)->toBe('Redis refused INFO.')
        ->and($queues->state)->toBe(ReadState::Unavailable)
        ->and($queues->message)->toBe('The queues could not be read.');
});

it('refuses a bad failed-job id and run id without HTTP', function () use ($act): void {
    $retry = ($this->portal)()->retryFailedJob('a/b', $act());
    $forget = ($this->portal)()->forgetFailedJob('a/b', $act());
    $run = ($this->portal)()->artisanRun('12x');

    expect($retry->isRefused())->toBeTrue()
        ->and($retry->message)->toBe('Not a failed job id.')
        ->and($forget->isRefused())->toBeTrue()
        ->and($run->state)->toBe(ReadState::Unavailable)
        ->and($this->m->paths)->toBe([]);
});

/** APM on the member (this test app): its own environments, every read faked. */
$apm = static function (OpsApp $row, array $scopes = ['read', 'apm']): void {
    config()->set('ops.apm.connection', 'nightowl');
    config()->set('ops.apm.environments', ['shop', 'shop-staging']);
    ApmFakes::overview();
    ApmFakes::requests();
    ApmFakes::issues();
    ApmFakes::breakdown('App\Jobs\Ship');
    $row->update(['scopes' => $scopes]);
};

it('sends APM reads signed with their filters under scope apm', function () use ($apm): void {
    $apm($this->row);
    $seen = [];
    $this->m->observe = static function (array $answer, ClientRequest $request) use (&$seen): void {
        $seen[] = [(string) parse_url($request->url(), PHP_URL_PATH), (string) parse_url($request->url(), PHP_URL_QUERY), $request->header('Signature-Input')[0] ?? ''];
    };
    $query = new ApmQuery('shop', ApmRange::Day, 5);

    $remote = ($this->portal)()->apmRoutes($query);
    $local = app(AppConnections::class)->local()->apmRoutes($query);

    expect($seen)->toHaveCount(1)
        ->and($seen[0][0])->toBe('/ops-agent/v1/apm/requests')
        ->and($seen[0][1])->toBe('environment=shop&range=24h&limit=5')
        ->and($seen[0][2])->toContain('@query')
        ->and($remote->state)->toBe(ReadState::Ok)
        ->and($remote->state)->toBe($local->state)
        ->and($remote->message)->toBe($local->message)
        ->and($remote->data)->toBe($local->data)
        ->and($remote->data[0]['route'])->toBe('POST /api/orders');
});

it('refuses an APM read the registry does not grant', function () use ($apm, $failures): void {
    $apm($this->row, ['read']);

    $outcome = ($this->portal)()->apmOverview(new ApmQuery('shop', ApmRange::Day));

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('portal is not granted this scope in the registry.')
        ->and($this->m->paths)->toBe([])
        ->and($failures())->toBe(0)
        ->and(app(CircuitBreaker::class)->allows('portal'))->toBeTrue();
});

it('shows the agent\'s refusal of a bad filter as the local outcome', function () use ($apm, $failures): void {
    $apm($this->row);
    $query = new ApmQuery('other', ApmRange::Day);
    app(CircuitBreaker::class)->recordFailure('portal');
    app(CircuitBreaker::class)->recordFailure('portal');
    $before = $failures();

    $remote = ($this->portal)()->apmIssues($query, null);
    $local = app(AppConnections::class)->local()->apmIssues($query, null);

    expect($remote->state)->toBe(ReadState::Unavailable)
        ->and($remote->message)->toBe('Not an APM environment of this app.')
        ->and($remote->state)->toBe($local->state)
        ->and($remote->message)->toBe($local->message)
        ->and($remote->data)->toBe($local->data)
        ->and($this->m->paths)->toHaveCount(1)
        ->and($before)->toBe(2)
        ->and($failures())->toBe(0);
});

it('maps the agent\'s scope 403 to the console message, not the refusal arm', function () use ($apm): void {
    $apm($this->row);
    config()->set('ops.agent.scopes', ['read']);

    $outcome = ($this->portal)()->apmOverview(new ApmQuery('shop', ApmRange::Day));

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Portal does not let this console read this (its ops.agent.scopes).')
        ->and($this->m->paths)->toHaveCount(1);
});

it('unwraps a missing issue and timeline to ok(null), as the local outcome', function () use ($apm): void {
    $apm($this->row);
    app()->instance(RequestsRead::class, new class extends RequestsRead
    {
        public function __construct() {}

        public function timeline(string $environment, string $trace): ReadOutcome
        {
            return ReadOutcome::ok(null);
        }
    });
    $query = new ApmQuery('shop', ApmRange::Day);
    $local = app(AppConnections::class)->local();

    $remoteIssue = ($this->portal)()->apmIssue(8, $query);
    $remoteTimeline = ($this->portal)()->apmTimeline(ApmFakes::Trace, 'shop');

    expect($this->m->paths)->toBe(['/ops-agent/v1/apm/issues/8', '/ops-agent/v1/apm/timeline/'.ApmFakes::Trace])
        ->and($remoteIssue->state)->toBe(ReadState::Ok)
        ->and($remoteIssue->data)->toBeNull()
        ->and($remoteTimeline->state)->toBe(ReadState::Ok)
        ->and($remoteTimeline->data)->toBeNull()
        ->and($local->apmIssue(8, $query)->data)->toBeNull()
        ->and($local->apmIssue(8, $query)->state)->toBe(ReadState::Ok)
        ->and($local->apmTimeline(ApmFakes::Trace, 'shop')->data)->toBeNull()
        ->and(($this->portal)()->apmIssue(7, $query)->data)->toBe($local->apmIssue(7, $query)->data);
});

it('sends nothing for a malformed hash, a non-UUID trace or a negative issue id', function () use ($apm): void {
    $apm($this->row);
    $query = new ApmQuery('shop', ApmRange::Day);
    $portal = ($this->portal)();

    $outcomes = [
        $portal->apmRoute('../health', $query),
        $portal->apmRoute(strtoupper(md5('x')), $query),
        $portal->apmTimeline('not-a-uuid', 'shop'),
        $portal->apmIssue(-1, $query),
    ];

    foreach ($outcomes as $outcome) {
        expect($outcome->state)->toBe(ReadState::Ok)
            ->and($outcome->data)->toBeNull();
    }

    expect($this->m->paths)->toBe([]);
});

it('retries an APM read once after a connection failure, re-signed', function () use ($apm): void {
    $apm($this->row);
    $this->m->failFirst = 1;

    $outcome = ($this->portal)()->apmOverview(new ApmQuery('shop', ApmRange::Hour));
    $inputs = Http::recorded()->map(static fn (array $pair): string => (string) ($pair[0]->header('Signature-Input')[0] ?? ''))->all();

    preg_match_all('/nonce="([^"]+)"/', implode("\n", $inputs), $nonces);

    expect($outcome->isOk())->toBeTrue()
        ->and($this->m->paths)->toBe(['/ops-agent/v1/apm/overview', '/ops-agent/v1/apm/overview'])
        ->and($nonces[1])->toHaveCount(2)
        ->and($nonces[1][0])->not->toBe($nonces[1][1]);
});

it('still prepares a pooled read without a query', function (): void {
    $call = ($this->portal)()->pendingRead('health');

    expect($call)->toBeInstanceOf(PreparedFleetCall::class)
        ->and($call->request->url)->toEndWith('/ops-agent/v1/health')
        ->and(parse_url($call->request->url, PHP_URL_QUERY))->toBeNull();
});
