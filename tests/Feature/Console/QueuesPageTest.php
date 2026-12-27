<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Audit;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

uses(InteractsWithConsole::class);

$views = static fn (): int => AuditEntry::query()->where('action', AuditAction::ViewQueues->value)->count();

it('shows the current app\'s queue depths and audits view.queues once on mount', function () use ($views): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $redis = $this->fakeRedis([
        'llen rho_database_queues:default' => 17,
        'zcard rho_database_queues:default:delayed' => 4,
        'zcard rho_database_queues:default:reserved' => 2,
        'llen platform_database_queues:default' => 23,
    ]);
    $this->actingAsVerifiedOperator();

    $this->get('/ops/self/queues')
        ->assertOk()
        ->assertSee('Queue depths')
        ->assertSeeInOrder(['RHO', 'default', '17', '4', '2'])
        ->assertSee('Platform')
        ->assertSee('23')
        ->assertSee('Laravel Horizon is not installed');

    expect($views())->toBe(1)
        ->and(collect($redis->sent)->pluck(0)->unique()->values()->all())->toBe(['llen', 'zcard']);

    Filament::setCurrentPanel('ops');
    Livewire::test(Queues::class)->call('$refresh')->call('$refresh');

    expect($views())->toBe(2);
});

it('sits before Audit in the menu', function (): void {
    expect(ConsolePanelProvider::Pages)->toContain(Queues::class)
        ->and(array_search(Queues::class, ConsolePanelProvider::Pages, true))
        ->toBeLessThan(array_search(Audit::class, ConsolePanelProvider::Pages, true));
});

it('shows Horizon embedded, and the unlock form only to operate, when Horizon is installed', function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => true);
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->fakeRedis();
    $this->actingAsVerifiedOperator();

    expect(Queues::getNavigationLabel())->toBe('Horizon');

    $this->get('/ops/self/queues')
        ->assertOk()
        ->assertSee('src="'.url('ops/horizon').'"', false)
        ->assertSee('Queue depths')
        ->assertDontSee('Retrying jobs and monitoring tags needs a step-up')
        ->assertDontSee('not installed');

    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->fakeRedis();
    $operator = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);

    $this->get('/ops/self/queues')->assertOk()
        ->assertSee('Retrying jobs and monitoring tags needs a step-up')
        ->assertSee('Unlock for 5 minutes');

    $this->steppedUp($operator);

    $this->get('/ops/self/queues')->assertOk()
        ->assertSee('Unlocked')
        ->assertDontSee('Retrying jobs and monitoring tags needs a step-up');
});

it('says Horizon is not installed and shows no iframe when it is absent', function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => false);
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->fakeRedis();
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);

    expect(Queues::getNavigationLabel())->toBe('Queues');

    $this->get('/ops/self/queues')
        ->assertOk()
        ->assertSee('Laravel Horizon is not installed')
        ->assertDontSee('<iframe', false)
        ->assertDontSee('Unlock for 5 minutes');
});

it('refuses a wrong step-up code on the Queues page', function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => true);
    $this->bootConsole();
    $this->fakeRedis();
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);
    Filament::setCurrentPanel('ops');

    Livewire::test(Queues::class)
        ->assertSee('Unlock for 5 minutes')
        ->set('stepUpCode', '000000')
        ->call('confirmStepUp')
        ->assertSet('stepUpError', 'That code is not right.')
        ->assertSet('stepUpCode', '');

    expect(app(StepUp::class)->isFresh($user))->toBeFalse()
        ->and(AuditEntry::query()->where('action', AuditAction::StepUpFailed->value)->where('status', 'refused')->count())->toBe(1);

    Livewire::test(Queues::class)
        ->set('stepUpCode', $this->currentTotpCode($user))
        ->call('confirmStepUp')
        ->assertSet('stepUpError', null)
        ->assertSee('Unlocked');

    expect(app(StepUp::class)->isFresh($user))->toBeTrue();
});

it('renders the not-configured state with no AWS app', function () use ($views): void {
    $this->bootConsole();
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => []]);
    $this->actingAsVerifiedOperator();

    $this->get('/ops/self/queues')
        ->assertOk()
        ->assertSee('Not configured')
        ->assertSee('No AWS app is configured (ops.aws.apps).')
        ->assertDontSee('Queue depths');

    expect($views())->toBe(1);
});

it('shows an unreachable Redis as unavailable, not an error page', function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->fakeRedis(null);
    $this->actingAsVerifiedOperator();

    $this->get('/ops/self/queues')->assertOk()
        ->assertSee('Unavailable')
        ->assertSee('Redis is not reachable: RuntimeException.');
});

it('needs view', function (): void {
    $this->bootConsole();
    $this->actingAsVerifiedOperator(['infra_ops.operate']);

    $this->get('/ops/self/queues')->assertForbidden();
});

it('shows this console\'s own queues and failed job count, read in-process, above the AWS mapping', function (): void {
    $this->bootConsole(['app.name' => 'Console Self', 'ops.agent.queues.names' => ['default', 'mail']]);
    $this->useTwoAwsApps();
    $this->fakeRedis(['llen rho_database_queues:default' => 17]);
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
    app('queue.failer')->log('sync', 'mail', (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'x', 'data' => []]), new RuntimeException('failed'));
    $this->actingAsVerifiedOperator();

    $this->get('/ops/self/queues')
        ->assertOk()
        ->assertSeeInOrder(['data-ops-app-state="queues"', 'Queues on Console Self', 'default', 'mail', 'Failed jobs: 1', 'App\Jobs\Ship', 'RuntimeException', 'Queue depths (Redis, AWS mapping)', 'RHO', '17'], false);
});

it('splits each of the app\'s queues into waiting, delayed and running', function (): void {
    $this->bootConsole(['app.name' => 'Console Self', 'ops.agent.queues.names' => ['reminders'], 'queue.failed' => ['driver' => 'null']]);
    Queue::fake();
    Carbon::setTestNow('2027-01-01 10:00:00');
    Queue::pushOn('reminders', 'App\Jobs\SendReminder');
    Queue::later(5, 'App\Jobs\SendReminder', '', 'reminders');
    Carbon::setTestNow('2027-01-01 10:03:00');
    $this->actingAsVerifiedOperator();

    $this->get('/ops/self/queues')
        ->assertOk()
        // Queue::fake() counts a delayed job as waiting too (pendingSize is its size).
        ->assertSeeInOrder(['Waiting', 'Delayed', 'Running', 'Oldest waiting', 'Total', 'data-ops-queue="reminders"', '<td class="io-mono">reminders</td>', '<td>2</td>', '<td>1</td>', '<td>0</td>', '<td>3m ago</td>', '<td>2</td>'], false);

    Carbon::setTestNow();
});
