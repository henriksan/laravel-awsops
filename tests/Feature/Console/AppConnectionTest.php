<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Agent\Readers\ScheduleRuns;
use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Connections\AppConnections;
use LaravelAwsOps\Connections\LocalConnection;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Connections\RemoteConnection;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet(['ops.agent.artisan.allowed' => ['about']]);
    Queue::fake();
    config()->set('ops.fleet', ['timeout' => 2, 'read_retries' => 1, 'breaker' => ['failures' => 3, 'cooldown_seconds' => 30], 'cache_store' => null]);

    Schema::create('failed_jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
    config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs']);
    app()->forgetInstance('queue.failer');

    $this->m = $this->member();
    $this->registerApp($this->m, 'portal', ['read', 'act:queues', 'act:cache', 'act:artisan']);
    $this->connections = app(AppConnections::class);
});

/** An OperatorAct as AppWrites builds it, stepped up just now. */
$act = static fn (): OperatorAct => new OperatorAct('1', 'Ada Operator', 'totp', now()->getTimestamp(), 1);

$failJob = static fn (): string => (string) app('queue.failer')->log(
    'sync',
    'default',
    (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => []]),
    new RuntimeException('failed'),
);

it('gives identical outcomes for every read local and remote', function (string $read) use ($failJob): void {
    $failJob();
    $failJob();

    $local = $this->connections->local()->{$read}();
    $remote = $this->connections->for('portal')->{$read}();

    expect($local->state)->toBe($remote->state)
        ->and($local->message)->toBe($remote->message)
        ->and($local->data)->toBe($remote->data);

    if ($read === 'queues') {
        expect($local->data['failed']['count'])->toBe(2)
            ->and($remote->data['failed']['count'])->toBe(2);
    }
})->with(['health', 'queues', 'cache', 'database', 'schedule', 'horizon', 'about']);

it('shows an artisan run the same through both connections', function () use ($act): void {
    $started = $this->connections->for('portal')->runArtisan('about', $act());

    expect($started->isSucceeded())->toBeTrue()
        ->and($started->message)->toBe('Queued on Portal.');

    $id = (string) $started->data['run'];
    $local = $this->connections->local()->artisanRun($id);
    $remote = $this->connections->for('portal')->artisanRun($id);

    expect($local->state)->toBe(ReadState::Ok)
        ->and($remote->state)->toBe(ReadState::Ok)
        ->and($local->data)->toBe($remote->data)
        ->and($local->data['command'])->toBe('about');
});

it('forgets a cache key the same way local and remote', function () use ($act): void {
    $local = $this->connections->local();
    $remote = $this->connections->for('portal');

    Cache::put('report:1', 'x');
    $localResult = $local->forgetCacheKey('report:1', $act());

    Cache::put('report:1', 'x');
    $remoteResult = $remote->forgetCacheKey('report:1', $act());

    expect($localResult->isSucceeded())->toBeTrue()
        ->and($localResult->data)->toBe(['forgotten' => true, 'existed' => true])
        ->and($localResult->message)->toBe('Forgot the cache key on '.config('app.name').'.')
        ->and($remoteResult->isSucceeded())->toBeTrue()
        ->and($remoteResult->data)->toBe(['forgotten' => true, 'existed' => true])
        ->and($remoteResult->message)->toBe('Forgot the cache key on Portal.')
        ->and(Cache::has('report:1'))->toBeFalse();

    $reservedLocal = $local->forgetCacheKey('ops-agent:nonce', $act());
    $reservedRemote = $remote->forgetCacheKey('ops-agent:nonce', $act());

    expect($reservedLocal->isRefused())->toBeTrue()
        ->and($reservedLocal->message)->toBe('Not a key this agent forgets.')
        ->and($reservedRemote->isRefused())->toBeTrue()
        ->and($reservedRemote->message)->toBe('Not a key this agent forgets.');

    // The local act writes no agent-style row; the remote one is audited by the member.
    expect(AuditEntry::query()->where('action', 'agent.cache_forget')->count())->toBe(1);
});

it('gives local data as wire types', function (): void {
    $runs = [[
        'task' => 'report',
        'took' => 2.0,
        'nested' => ['a' => [1, 2.5, ['b' => null]], 'c' => true],
        'at' => Carbon::parse('2026-12-03 10:00:00'),
    ]];
    Cache::store(config('ops.agent.cache_store'))->put(ScheduleRuns::CacheKey, $runs);

    $outcome = $this->connections->local()->schedule();

    expect($outcome->isOk())->toBeTrue()
        ->and($outcome->data)->toBe(['runs' => json_decode((string) json_encode($runs), true)])
        ->and($outcome->data['runs'][0]['took'])->toBe(2)
        ->and($outcome->data['runs'][0]['at'])->toBeString();
});

it('finds a connection by key', function (): void {
    $self = $this->connections->for('self');
    $portal = $this->connections->for('portal');

    expect($self)->toBeInstanceOf(LocalConnection::class)
        ->and($self->isLocal())->toBeTrue()
        ->and($self->key())->toBe('self')
        ->and($portal)->toBeInstanceOf(RemoteConnection::class)
        ->and($portal->key())->toBe('portal')
        ->and($portal->isLocal())->toBeFalse()
        ->and($this->connections->for('nope'))->toBeNull();
});

it('connects to the selected app, this console when none is selected', function (): void {
    expect($this->connections->selected())->toBeInstanceOf(LocalConnection::class);

    app(SelectedApp::class)->select('portal');
    $selected = $this->connections->selected();

    expect($selected)->toBeInstanceOf(RemoteConnection::class)
        ->and($selected?->key())->toBe('portal');
});

it('never connects to a key reserved by the console\'s URLs', function (): void {
    // Inserted directly, past the registry's refusal.
    $this->registerApp($this->member('other.test'), 'application');

    expect(OpsApp::query()->where('key', 'application')->exists())->toBeTrue()
        ->and($this->connections->for('application'))->toBeNull()
        ->and(app(SelectedApp::class)->exists('application'))->toBeFalse();
});

it('reads this console\'s APM through AppApm, redacted, as wire types', function (): void {
    config()->set('ops.apm.environments', ['shop']);
    ApmFakes::requests();

    $outcome = $this->connections->local()->apmTimeline(ApmFakes::Trace, 'shop');

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data['request']['url'])->toBe('/api/orders?token=[redacted]')
        ->and($outcome->data['request']['duration_ms'])->toBe(300)
        ->and($outcome->data['request']['status'])->toBe(500)
        ->and($outcome->data['events'][0]['duration_ms'])->toBe(1.5)
        ->and($outcome->data['truncated'])->toBeFalse();
});

it('answers a refused APM filter unavailable with the reader\'s fixed message', function (): void {
    config()->set('ops.apm.environments', ['shop']);
    ApmFakes::issues();

    $outcome = $this->connections->local()->apmIssues(new ApmQuery('shop', ApmRange::Day), 'deleted');

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('Not an issue status: use open, resolved, ignored or all.')
        ->and($outcome->message)->not->toContain('deleted');
});

it('reports this console\'s APM context from its own config', function (): void {
    config()->set('ops.apm.environments', ['shop', 'shop-staging']);
    config()->set('ops.apm.connection', null);

    $outcome = $this->connections->local()->apmContext();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBe([
            'environments' => ['shop', 'shop-staging'],
            'configured' => NightOwlDatabase::isConfigured(),
            'issue_status' => IssueStatus::connectionName() !== null,
        ])
        ->and($outcome->data['configured'])->toBeFalse()
        ->and($outcome->data['issue_status'])->toBeFalse();
});
