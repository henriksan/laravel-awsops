<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Connections\CircuitBreaker;
use LaravelAwsOps\Connections\FleetOverview;
use LaravelAwsOps\Connections\LocalConnection;
use LaravelAwsOps\Filament\Fleet\LocalFleetRow;
use LaravelAwsOps\Filament\Pages\Fleet;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Tests\Support\AlarmFixtures;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use LaravelAwsOps\Tests\Support\SlowConnection;
use Livewire\Attributes\Defer;
use Livewire\Livewire;

// The Fleet page: one row per app. The first render calls nothing; the
// paired apps load in one parallel round bounded by ops.fleet.timeout,
// this console's own row in its own isolated, bounded request.

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet(['app.name' => 'Console Self']);
    config()->set('ops.fleet', ['timeout' => 2, 'read_retries' => 1, 'breaker' => ['failures' => 3, 'cooldown_seconds' => 30], 'cache_store' => null]);
    config()->set('ops.agent.deploy_commit', '0123456789abcdef0123456789abcdef01234567');
    config()->set('ops.apm.connection', null);
    config()->set('queue.failed', ['driver' => 'null']);
    app()->forgetInstance('queue.failer');
    Cache::flush();

    $this->portal = $this->member('portal.test');
    $this->rho = $this->member('rho.test');
    $this->registerApp($this->portal, 'portal', ['read']);
    $this->registerApp($this->rho, 'rho', ['read']);

    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

/** Bind a SlowConnection as this console's own connection. */
$slow = static function (float $delay, ?array $reads = null): SlowConnection {
    $connection = new SlowConnection(app(LocalConnection::class), $delay, $reads);
    app()->instance(LocalConnection::class, $connection);

    return $connection;
};

/** The Fleet page's rows by key. */
$rows = static fn ($page): array => collect($page->get('rows'))->keyBy('key')->all();

$failures = static fn (string $key): int => (int) (Cache::get("ops-fleet:breaker:{$key}")['failures'] ?? 0);

it('renders without calling any app or reading locally', function () use ($slow): void {
    $local = $slow(1.0);

    $response = $this->get(Fleet::getUrl())->assertOk()
        ->assertSeeInOrder(['data-fleet-row="self"', 'Loading…', 'data-fleet-row="portal"', 'Loading…', 'data-fleet-row="rho"', 'Loading…'], false);
    $html = (string) $response->getContent();

    expect($html)->toContain('x-init="$wire.__lazyLoad(');

    Http::assertNothingSent();
    expect($this->portal->paths)->toBe([])
        ->and($this->rho->paths)->toBe([])
        ->and($local->calls)->toBe([])
        ->and(AuditEntry::query()->where('action', AuditAction::ViewFleet->value)->count())->toBe(1);
});

it('loads the self row in its own isolated request', function (): void {
    $html = $this->get(Fleet::getUrl())->assertOk()->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();
    $node = (new DOMXPath($document))->query('//*[@data-fleet-row="self"]')->item(0);

    expect($node)->not->toBeNull();

    $snapshot = json_decode((string) $node->getAttribute('wire:snapshot'), true);

    expect($snapshot['memo']['lazyLoaded'])->toBeFalse()
        ->and($snapshot['memo']['lazyIsolated'])->toBeTrue();

    $attributes = (new ReflectionClass(LocalFleetRow::class))->getAttributes(Defer::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->getArguments())->toBe([]);
});

it('loads every remote app in parallel', function () use ($rows): void {
    $page = Livewire::test(Fleet::class);
    $before = AuditEntry::query()->count();

    $page->call('load');
    $loaded = $rows($page);
    $self = app(FleetOverview::class)->localRow();

    foreach ([$this->portal, $this->rho] as $member) {
        expect($member->paths)->toEqualCanonicalizing(['/ops-agent/v1/health', '/ops-agent/v1/queues', '/ops-agent/v1/app']);
    }

    expect($loaded['portal']['reach'])->toBe('ok')
        ->and($loaded['rho']['reach'])->toBe('ok')
        ->and($loaded['portal']['queueDepth'])->toBe($self->queueDepth)
        ->and($loaded['portal']['failedJobs'])->toBe($self->failedJobs)
        ->and($loaded['portal']['deployCommit'])->toBe($self->deployCommit)
        ->and($loaded['portal']['deployCommit'])->toBe('0123456789ab')
        ->and(AuditEntry::query()->count())->toBe($before);
});

it('never delays the remote rows with a slow local collector', function () use ($slow, $rows): void {
    config()->set('ops.fleet.timeout', 1);
    $local = $slow(1.2);
    $page = Livewire::test(Fleet::class);

    $start = hrtime(true);
    $page->call('load');
    $elapsed = (hrtime(true) - $start) / 1e9;
    $loaded = $rows($page);

    expect($elapsed)->toBeLessThan(1.0)
        ->and($local->calls)->toBe([])
        ->and($loaded['portal']['reach'])->toBe('ok')
        ->and($loaded['rho']['reach'])->toBe('ok');
});

it('bounds the self row between reads', function () use ($slow): void {
    config()->set('ops.fleet.timeout', 0.2);
    $local = $slow(0.3, ['health']);

    $start = hrtime(true);
    $row = Livewire::withoutLazyLoading()->test(LocalFleetRow::class);
    $elapsed = (hrtime(true) - $start) / 1e9;
    $data = $row->get('row');

    expect($local->calls)->toBe(['health'])
        ->and($data['reach'])->toBe('slow')
        ->and($data['note'])->toBe("This console's own reads took longer than 0.2 s; queues, last deploy not read.")
        ->and($data['database'])->toBe('ok')
        ->and($data['cache'])->toBe('ok')
        ->and($elapsed)->toBeLessThan(0.6);

    $row->assertSee("This console's own reads took longer than 0.2 s; queues, last deploy not read.");
});

it('names the error rate as skipped too when NightOwl is configured', function () use ($slow): void {
    config()->set('ops.fleet.timeout', 0.2);
    config()->set('ops.apm.connection', 'nightowl');
    ApmFakes::overview();
    $slow(0.3, ['health']);

    $data = Livewire::withoutLazyLoading()->test(LocalFleetRow::class)->get('row');

    expect($data['note'])->toBe("This console's own reads took longer than 0.2 s; queues, last deploy, error rate not read.");
});

it('fills the self row with fast reads', function (): void {
    $data = Livewire::withoutLazyLoading()->test(LocalFleetRow::class)->get('row');
    $queues = app(LocalConnection::class)->queues()->data;

    expect($data['reach'])->toBe('ok')
        ->and($data['key'])->toBe('self')
        ->and($data['failedJobs'])->toBe($queues['failed']['count'] ?? null)
        ->and($data['queueDepth'])->toBe(collect($queues['queues'])->pluck('size')->filter(fn ($size) => is_int($size))->whenEmpty(fn () => null, fn ($sizes) => $sizes->sum()))
        ->and($data['deployCommit'])->toHaveLength(12);
});

it('marks a remote app timing out without holding the others (fake)', function () use ($rows, $failures): void {
    $this->rho->unreachable = true;

    $page = Livewire::test(Fleet::class)->call('load');
    $loaded = $rows($page);

    expect($loaded['rho']['reach'])->toBe('unreachable')
        ->and($loaded['rho']['note'])->toBe('Unreachable within 2 s')
        ->and($loaded['portal']['reach'])->toBe('ok')
        ->and($this->rho->paths)->toHaveCount(3)
        ->and($failures('rho'))->toBe(1)
        ->and($failures('portal'))->toBe(0);

    foreach ([...$this->rho->options, ...$this->portal->options] as $options) {
        expect($options['timeout'])->toEqual(2)
            ->and($options['connect_timeout'])->toEqual(2);
    }

    $page->assertSee('Unreachable within 2 s');
});

it('stays within its time budget with real timeouts and a slow local (parallel proof)', function () use ($slow, $rows): void {
    if (! function_exists('stream_socket_server')) {
        $this->markTestSkipped('No sockets.');
    }

    $listeners = [];
    $ports = [];

    foreach ([0, 1] as $i) {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($server === false) {
            $this->markTestSkipped("Cannot listen: {$errstr}");
        }

        $listeners[] = $server;
        $ports[] = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    }

    $this->app->detectEnvironment(static fn (): string => 'local');

    try {
        config()->set('ops.fleet.timeout', 1);
        OpsApp::query()->where('key', 'rho')->delete();
        $this->registerApp($this->member("127.0.0.1:{$ports[0]}"), 'rho', ['read'], 'http');
        $this->registerApp($this->member("127.0.0.1:{$ports[1]}"), 'mag', ['read'], 'http');
        Http::allowStrayRequests(['http://127.0.0.1:*']);
        $local = $slow(1.5);
        $page = Livewire::test(Fleet::class);

        $start = hrtime(true);
        $page->call('load');
        $elapsed = (hrtime(true) - $start) / 1e9;
        $loaded = $rows($page);

        expect($elapsed)->toBeLessThan(1.8)
            ->and($loaded['rho']['reach'])->toBe('unreachable')
            ->and($loaded['mag']['reach'])->toBe('unreachable')
            ->and($loaded['portal']['reach'])->toBe('ok')
            ->and($local->calls)->toBe([]);
    } finally {
        $this->app->detectEnvironment(static fn (): string => 'testing');

        foreach ($listeners as $listener) {
            fclose($listener);
        }
    }
});

it('does not call untrusted or unscoped apps', function () use ($rows): void {
    OpsApp::query()->where('key', 'portal')->update(['status' => AppStatus::Untrusted->value]);
    OpsApp::query()->where('key', 'rho')->update(['scopes' => json_encode([])]);

    $loaded = $rows(Livewire::test(Fleet::class)->call('load'));

    expect($loaded['portal']['reach'])->toBe('untrusted')
        ->and($loaded['rho']['reach'])->toBe('refused')
        ->and($loaded['rho']['note'])->toBe('no read scope')
        ->and($this->portal->paths)->toBe([])
        ->and($this->rho->paths)->toBe([]);
});

it('does not call an app whose breaker is open', function () use ($rows): void {
    $breaker = app(CircuitBreaker::class);

    foreach (range(1, 3) as $ignored) {
        $breaker->recordFailure('portal');
    }

    $page = Livewire::test(Fleet::class)->call('load');
    $loaded = $rows($page);

    expect($this->portal->paths)->toBe([])
        ->and($loaded['portal']['reach'])->toBe('not_answering')
        ->and($loaded['portal']['note'])->toBe('retry in 30 s')
        ->and($loaded['rho']['reach'])->toBe('ok');

    $page->assertSee('Not answering, retry in 30 s');
});

it('counts open alarms from the AWS mapping', function () use ($rows): void {
    $this->useTwoAwsApps();
    $this->routeAws([
        'DescribeAlarms' => static fn (array $args): array => [
            'MetricAlarms' => $args['AlarmNamePrefix'] === 'rhoaws-ops-'
                ? [AlarmFixtures::metricAlarm('rhoaws-ops-a', 'ALARM'), AlarmFixtures::metricAlarm('rhoaws-ops-b', 'ALARM'), AlarmFixtures::metricAlarm('rhoaws-ops-c', 'OK')]
                : [],
            'CompositeAlarms' => [],
        ],
    ]);

    $self = Livewire::withoutLazyLoading()->test(LocalFleetRow::class)->call('loadAlarms');

    expect($self->get('alarms'))->toBe(['count' => 2, 'note' => null]);

    $loaded = $rows(Livewire::test(Fleet::class)->call('loadAlarms'));

    expect($loaded['portal']['openAlarms'])->toBeNull()
        ->and($loaded['portal']['alarmsNote'])->toBe('no AWS mapping');
});

it('shows the error rate for this console only', function (): void {
    config()->set('ops.apm.connection', 'nightowl');
    ApmFakes::overview(static fn ($scope): array => ApmFakes::overviewData($scope, [
        'totals' => ['requests' => 200, 'client_errors' => 0, 'server_errors' => 5, 'avg_ms' => 1.0, 'p95_ms' => 2.0, 'exceptions' => 0, 'jobs_processed' => 0, 'jobs_failed' => 0, 'jobs_released' => 0],
    ]));

    Livewire::withoutLazyLoading()->test(LocalFleetRow::class)->assertSee('2.5 %');

    Livewire::test(Fleet::class)->call('load')
        ->assertSee('title="APM per app arrives with Sprint 8"', false);
});

it('shows a zero and a full error rate for this console', function (int $errors, string $shown): void {
    config()->set('ops.apm.connection', 'nightowl');
    ApmFakes::overview(static fn ($scope): array => ApmFakes::overviewData($scope, [
        'totals' => ['requests' => 200, 'client_errors' => 0, 'server_errors' => $errors, 'avg_ms' => 1.0, 'p95_ms' => 2.0, 'exceptions' => 0, 'jobs_processed' => 0, 'jobs_failed' => 0, 'jobs_released' => 0],
    ]));

    Livewire::withoutLazyLoading()->test(LocalFleetRow::class)->assertSee($shown);
})->with([
    'no server errors' => [0, '0.0 %'],
    'every request failed' => [200, '100.0 %'],
]);

it('restarts both rows on refresh without serialising them', function () use ($slow): void {
    $html = $this->get(Fleet::getUrl())->assertOk()->getContent();

    expect($html)->toContain('wire:click="refresh"')
        ->and($html)->toContain('x-on:click="$dispatch(\'ops-fleet-refresh\')"');

    $local = $slow(0.0);
    $row = Livewire::withoutLazyLoading()->test(LocalFleetRow::class);

    expect($local->calls)->toBe(['health', 'queues', 'about']);

    $row->dispatch('ops-fleet-refresh');

    expect($local->calls)->toBe(['health', 'queues', 'about', 'health', 'queues', 'about']);
});

it('needs View', function () use ($slow): void {
    $this->actingAsVerifiedOperator([], email: 'no-view@example.test');
    $local = $slow(0.0);

    $this->get(Fleet::getUrl())->assertForbidden();

    Livewire::withoutLazyLoading()->test(LocalFleetRow::class)->assertForbidden();

    expect($local->calls)->toBe([]);
});
