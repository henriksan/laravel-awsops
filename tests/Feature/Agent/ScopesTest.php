<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\AgentSigner;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

$readRoutes = ['v1/health', 'v1/queues', 'v1/cache', 'v1/database', 'v1/schedule', 'v1/horizon', 'v1/app'];

/** The APM reads (scope apm), each with parameters it accepts; none needs a NightOwl connection to answer. */
$apmRoutes = [
    'v1/apm/context',
    'v1/apm/overview',
    'v1/apm/requests',
    'v1/apm/routes/'.md5('POST /api/orders'),
    'v1/apm/issues',
    'v1/apm/issues/7',
    'v1/apm/timeline/0b5d2b6e-7a43-4d1e-9a51-3c2f6f0e8d11',
    'v1/apm/breakdown?'.http_build_query(['type' => 'job']),
];

/** Each act route: its scope and the status it answers when allowed. */
$actRoutes = [
    'retry a failed job' => ['act:queues', 200],
    'forget a failed job' => ['act:queues', 200],
    'forget a cache key' => ['act:cache', 200],
    'run a command' => ['act:artisan', 202],
    'show a run' => ['act:artisan', 200],
    'set an issue status' => ['act:apm', 200],
];

/**
 * A failed job for each failed-job route, a cache key, a run owned by
 * the console key and a faked NightOwl issue (its status changes are
 * recorded): the things the act routes would change.
 *
 * @return array{retry: string, forget: string, run: int, changes: ArrayObject<int, array<int, mixed>>}
 */
$seed = function (): array {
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
    Queue::fake();

    $fail = static fn (): string => (string) app('queue.failer')->log('sync', 'default', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship']), new RuntimeException('x'));
    Cache::put('report:1', 'x');
    $run = ArtisanRun::query()->create([
        'user_id' => 'agent:'.substr($this->consoleKey->keyId(), 0, 32),
        'command_line' => 'about',
        'status' => ArtisanRunStatus::Succeeded,
    ]);

    config(['ops.apm.connection' => 'nightowl', 'ops.apm.write_connection' => 'nightowl_writer', 'ops.apm.environments' => ['shop']]);
    $changes = ApmFakes::issues();

    return ['retry' => $fail(), 'forget' => $fail(), 'run' => $run->id, 'changes' => $changes];
};

/**
 * Call an act route, signed with the operator (bound to the test case).
 *
 * @param  array{retry: string, forget: string, run: int, changes: ArrayObject<int, array<int, mixed>>}  $seeded
 */
$act = function (string $route, array $seeded): TestResponse {
    return match ($route) {
        'retry a failed job' => $this->agentPost("v1/queues/failed/{$seeded['retry']}/retry", []),
        'forget a failed job' => $this->agentPost("v1/queues/failed/{$seeded['forget']}/forget", []),
        'forget a cache key' => $this->agentPost('v1/cache/forget', ['key' => 'report:1']),
        'run a command' => $this->agentPost('v1/artisan', ['command' => 'about']),
        'show a run' => $this->agentSend(
            'GET',
            $url = $this->agentUrl("v1/artisan/{$seeded['run']}"),
            AgentSigner::headers($this->consoleKey, 'GET', $url, '', 'Operator One'),
        ),
        'set an issue status' => $this->agentPost('v1/apm/issues/7/status', ['environment' => 'shop', 'status' => 'resolved']),
    };
};

/**
 * Nothing the act routes change has changed.
 *
 * @param  array{retry: string, forget: string, run: int, changes: ArrayObject<int, array<int, mixed>>}  $seeded
 */
$unchanged = static function (array $seeded): void {
    expect($seeded['changes']->getArrayCopy())->toBe([])
        ->and(app('queue.failer')->find($seeded['retry']))->not->toBeNull()
        ->and(app('queue.failer')->find($seeded['forget']))->not->toBeNull()
        ->and(Cache::get('report:1'))->toBe('x')
        ->and(ArtisanRun::query()->count())->toBe(1)
        ->and(Queue::pushedRaw())->toHaveCount(0);
    Queue::assertNothingPushed();
};

it('lets a read key read but not act', function (string $route) use ($seed, $act, $unchanged, $actRoutes): void {
    [$scope] = $actRoutes[$route];
    $this->bootAgent(grants: ['read']);
    $seeded = $seed->call($this);

    $this->agentGet('v1/health')->assertOk();
    $response = $act->call($this, $route, $seeded);

    $response->assertForbidden()->assertJsonPath('state', 'refused');
    $this->assertAgentSigned($response);
    $unchanged($seeded);

    $row = AuditEntry::query()->where('action', AuditAction::AgentRefused->value)->sole();
    expect($row->status)->toBe('refused')
        ->and($row->details['scope'])->toBe($scope)
        ->and($row->user_email)->toBe('Operator One');
})->with(array_keys($actRoutes));

it('lets the agent\'s config forbid an act scope even when granted', function (string $forbidden) use ($seed, $act, $actRoutes): void {
    $cap = array_values(array_diff(array_map(static fn (Scope $s): string => $s->value, Scope::cases()), [$forbidden]));
    $this->bootAgent(cap: $cap);
    $seeded = $seed->call($this);

    foreach ($actRoutes as $route => [$scope, $status]) {
        $response = $act->call($this, $route, $seeded);

        if ($scope === $forbidden) {
            $response->assertForbidden();
        } else {
            $response->assertStatus($status);
        }
    }

    match ($forbidden) {
        'act:queues' => expect(app('queue.failer')->find($seeded['retry']))->not->toBeNull()
            ->and(app('queue.failer')->find($seeded['forget']))->not->toBeNull()
            ->and(Cache::has('report:1'))->toBeFalse()
            ->and(ArtisanRun::query()->count())->toBe(2)
            ->and($seeded['changes'])->toHaveCount(1),
        'act:cache' => expect(Cache::get('report:1'))->toBe('x')
            ->and(app('queue.failer')->find($seeded['forget']))->toBeNull()
            ->and(ArtisanRun::query()->count())->toBe(2)
            ->and($seeded['changes'])->toHaveCount(1),
        'act:artisan' => expect(ArtisanRun::query()->count())->toBe(1)
            ->and(Cache::has('report:1'))->toBeFalse()
            ->and(app('queue.failer')->find($seeded['retry']))->toBeNull()
            ->and($seeded['changes'])->toHaveCount(1),
        'act:apm' => expect($seeded['changes']->getArrayCopy())->toBe([])
            ->and(ArtisanRun::query()->count())->toBe(2)
            ->and(Cache::has('report:1'))->toBeFalse()
            ->and(app('queue.failer')->find($seeded['retry']))->toBeNull(),
    };
    expect(AuditEntry::query()->where('action', AuditAction::AgentRefused->value)->pluck('details')->pluck('scope')->unique()->all())
        ->toBe([$forbidden]);
})->with(['act:queues', 'act:cache', 'act:artisan', 'act:apm']);

it('needs both grant and cap', function () use ($seed, $act): void {
    $this->bootAgent(cap: ['read', 'act:cache'], grants: ['read']);
    $seeded = $seed->call($this);

    $act->call($this, 'forget a cache key', $seeded)->assertForbidden();
    expect(Cache::get('report:1'))->toBe('x');

    $this->bootAgent(cap: ['read', 'act:cache'], grants: ['read', 'act:cache']);
    $seeded = $seed->call($this);

    $act->call($this, 'forget a cache key', $seeded)->assertOk();
    expect(Cache::has('report:1'))->toBeFalse();
});

it('grants nothing by default', function () use ($seed, $act, $unchanged, $readRoutes, $apmRoutes, $actRoutes): void {
    $this->bootAgent(cap: []);
    $seeded = $seed->call($this);

    expect(config('ops.agent.scopes'))->toBe([]);
    foreach ([...$readRoutes, ...$apmRoutes] as $path) {
        $this->agentGet($path)->assertForbidden()->assertJsonPath('state', 'refused');
    }
    foreach (array_keys($actRoutes) as $route) {
        $act->call($this, $route, $seeded)->assertForbidden();
    }

    $unchanged($seeded);
});

it('treats unknown scope names as nothing', function () use ($readRoutes, $apmRoutes): void {
    $this->bootAgent(grants: ['act:everything', 'READ', 'APM']);

    foreach ([...$readRoutes, ...$apmRoutes] as $path) {
        $this->agentGet($path)->assertForbidden()->assertJsonPath('state', 'refused');
    }
});

it('lets an apm key read APM but not the read routes', function () use ($readRoutes, $apmRoutes): void {
    $this->bootAgent(grants: ['apm']);

    foreach ($apmRoutes as $path) {
        $response = $this->agentGet($path);

        $response->assertOk();
        $this->assertAgentSigned($response);
    }

    foreach ($readRoutes as $path) {
        $this->agentGet($path)->assertForbidden()->assertJsonPath('state', 'refused');
    }

    expect(AuditEntry::query()->where('action', AuditAction::AgentRefused->value)->count())->toBe(0);
});

it('lets a read key read but not APM', function () use ($apmRoutes): void {
    $this->bootAgent(grants: ['read']);

    $this->agentGet('v1/health')->assertOk();

    foreach ($apmRoutes as $path) {
        $response = $this->agentGet($path);

        $response->assertForbidden()->assertJsonPath('state', 'refused');
        $this->assertAgentSigned($response);
    }

    expect(AuditEntry::query()->count())->toBe(0);
});
