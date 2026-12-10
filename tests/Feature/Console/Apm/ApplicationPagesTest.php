<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview;
use LaravelAwsOps\Filament\Pages\Apm\CacheKeys;
use LaravelAwsOps\Filament\Pages\Apm\Commands;
use LaravelAwsOps\Filament\Pages\Apm\IssueDetail;
use LaravelAwsOps\Filament\Pages\Apm\Issues;
use LaravelAwsOps\Filament\Pages\Apm\Jobs;
use LaravelAwsOps\Filament\Pages\Apm\OutgoingRequests;
use LaravelAwsOps\Filament\Pages\Apm\Queries;
use LaravelAwsOps\Filament\Pages\Apm\Requests;
use LaravelAwsOps\Filament\Pages\Apm\RequestTimeline;
use LaravelAwsOps\Filament\Pages\Apm\RouteDetail;
use LaravelAwsOps\Filament\Pages\Apm\ScheduledTasks;
use LaravelAwsOps\Filament\Pages\Apps;
use LaravelAwsOps\Filament\Pages\Fleet;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

// Ported from the platform module's ApplicationPagesTest on ApmFakes. The
// NightOwl environment comes from ops.apm.environments (the module's "app",
// from infra-ops.apm.apps); status changes need ops.apm.write_connection.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    config([
        'ops.apm.connection' => 'nightowl',
        'ops.apm.write_connection' => 'nightowl_writer',
        'ops.apm.environments' => ['shop'],
    ]);
    Filament::setCurrentPanel('ops');
});

$issueAudits = static fn () => AuditEntry::query()->where('action', AuditAction::IssueStatusChanged->value)->orderBy('id')->get();

it('shows an app\'s overview: figures, charts and the slowest routes and queries', function (): void {
    $this->actingAsVerifiedOperator();
    $scopes = ApmFakes::overview();

    Livewire::test(ApplicationOverview::class)
        ->assertOk()
        ->assertSeeInOrder(['Activity', 'Requests', '1,234', '1/2/3xx', '1,187', '4xx', '10', '5xx', '37', 'Duration', 'p95', '182.4 ms'])
        ->assertSeeInOrder(['Application', 'Exceptions', '5', 'Jobs', '92', 'Failed', '2', 'Processed', '90'])
        ->assertSee(['Performance', 'Nodes', 'ip-10-0-1-5', '88.0 ms'])
        ->assertSee(['POST /api/orders', '912.5 ms', 'select * from "wallets" where "owner_id" = ?', '4,210 ms'], escape: true)
        // Filament's chart component sets options.animation.duration itself;
        // an `animation: false` option made it throw and draw nothing.
        ->assertDontSeeHtml('animation');

    expect($scopes[0]->environment)->toBe('shop')
        ->and($scopes[0]->range)->toBe(ApmRange::Day);
});

it('says so when there were no exceptions, and offers the ranges as a switch', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::overview(fn (ApmScope $scope): array => ApmFakes::overviewData($scope, ['totals' => ['requests' => 0, 'client_errors' => 0, 'server_errors' => 0, 'avg_ms' => null, 'p95_ms' => null, 'exceptions' => 0, 'jobs_processed' => 0, 'jobs_failed' => 0, 'jobs_released' => 0]]));

    Livewire::withQueryParams(['range' => '1h'])->test(ApplicationOverview::class)
        ->assertSee('No exceptions reported in the last hour.')
        ->assertSeeInOrder(['1H', '6H', '24H', '7D', '14D', '30D'])
        ->call('$set', 'range', '14d')
        ->assertSet('range', '14d')
        ->assertSee('No exceptions reported in the last 14 days.');
});

it('sets the pickers to the defaults it shows when the query string names none or an unknown one', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::overview();

    Livewire::test(ApplicationOverview::class)->assertSet('environment', 'shop')->assertSet('range', '24h');
    Livewire::withQueryParams(['range' => '1y', 'environment' => 'nope'])->test(ApplicationOverview::class)->assertSet('environment', 'shop')->assertSet('range', '24h');
    Livewire::withQueryParams(['range' => '7d'])->test(ApplicationOverview::class)->assertSet('range', '7d');
});

it('switches environment and range from the pickers, and ignores values it does not offer', function (): void {
    config(['ops.apm.environments' => ['shop', 'shop-staging']]);
    $this->actingAsVerifiedOperator();
    $scopes = ApmFakes::overview();

    Livewire::test(ApplicationOverview::class)
        ->assertSeeHtml('<option value="shop-staging"')
        ->set('environment', 'shop-staging')
        ->set('range', '7d')
        ->set('environment', 'shop; drop table')
        ->set('range', '1y');

    $last = $scopes[count($scopes) - 1];
    $previous = $scopes[count($scopes) - 3];

    expect([$previous->environment, $previous->range])->toBe(['shop-staging', ApmRange::Week])
        ->and([$last->environment, $last->range])->toBe(['shop', ApmRange::Day]);
});

it('shows why there is no data when the nightowl database cannot be read', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::overview(outcome: ReadOutcome::unavailable('NightOwl data is unavailable: the NightOwl database could not be read.'));

    Livewire::test(ApplicationOverview::class)
        ->assertOk()
        ->assertSee(['Unavailable', 'the NightOwl database could not be read']);
});

it('is in the Application group of the menu and needs view', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::overview();

    $this->get('/ops/self/application')->assertOk()->assertSee('Application');

    $this->actingAsVerifiedOperator([], email: 'nobody@example.test');
    $this->get('/ops/self/application')->assertForbidden();
});

it('is where /ops opens when APM is configured; /ops opens Nodes when it is not', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::overview();

    $this->get('/ops')->assertRedirect(url('/ops/self/application'));
    $this->get('/ops/self/application')->assertOk();

    config(['ops.apm.connection' => null]);

    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));
});

it('lists the routes, each linking to its detail', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::requests();

    Livewire::test(Requests::class)
        ->assertOk()
        ->assertSee(['POST /api/orders', '4,321', '41.5 ms', '120.3 ms', '179.3 s'])
        ->assertSeeHtml('application/requests/route?hash='.md5('POST /api/orders'));
});

it('shows a route with its figures, charts and recent requests linking to their timelines', function (): void {
    $this->actingAsVerifiedOperator();
    $calls = ApmFakes::requests();

    Livewire::withQueryParams(['hash' => md5('POST /api/orders')])
        ->test(RouteDetail::class)
        ->assertOk()
        ->assertSee(['POST /api/orders', '30.0 ms', '120.3 ms', '400.0 ms', 'Recent requests', '/api/orders?token=[redacted]', 'ip-10-0-1-5'])
        ->assertDontSee('token=*')
        ->assertSeeHtml('application/requests/trace?trace='.ApmFakes::Trace);

    expect($calls[0])->toBe(['route', md5('POST /api/orders')]);
});

it('does not query a route hash or trace that is not one', function (): void {
    $this->actingAsVerifiedOperator();
    $calls = ApmFakes::requests();

    Livewire::withQueryParams(['hash' => "x' or 1=1"])->test(RouteDetail::class)->assertOk()->assertSee('no requests in this range');
    Livewire::withQueryParams(['trace' => 'not-a-uuid'])->test(RequestTimeline::class)->assertOk()->assertSee('no request with this trace');

    expect($calls->getArrayCopy())->toBe([]);
});

it('shows a request\'s phases and timeline', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::requests();

    Livewire::withQueryParams(['trace' => ApmFakes::Trace])
        ->test(RequestTimeline::class)
        ->assertOk()
        ->assertDontSee('token=*')
        ->assertSee(['POST /api/orders?token=[redacted]', '500', '299.0 ms', '25 MB', 'Timeline', 'OrderController.php:42', 'Insufficient funds'])
        ->assertSee('select * from "wallets" where "owner_id" = ?');
});

it('lists the issues, each linking to its detail', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::issues();

    Livewire::test(Issues::class)
        ->assertOk()
        ->assertSee(['Shop\Exceptions\WalletException', 'Insufficient funds', 'open', '40'])
        ->assertSeeHtml('application/issues/issue?issue=7');
});

it('shows an issue with its stack trace, occurrences and activity, and no status buttons without operate or without a write connection', function (): void {
    ApmFakes::issues();

    $this->actingAsVerifiedOperator();

    Livewire::withQueryParams(['issue' => 7])
        ->test(IssueDetail::class)
        ->assertOk()
        ->assertSee(['Shop\Exceptions\WalletException', 'Stack trace', 'Wallet.php(88)', 'ip-10-0-1-5', 'NightOwl agent', 'resolved → open'])
        ->assertDontSee(['Resolve', 'Unlock for 5 minutes']);

    // Operate and a fresh step-up, but no write connection: still no buttons.
    config(['ops.apm.write_connection' => null]);
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate'], email: 'operate@example.test');
    $this->steppedUp($user);

    Livewire::withQueryParams(['issue' => 7])
        ->test(IssueDetail::class)
        ->assertOk()
        ->assertSee('Insufficient funds')
        ->assertDontSee(['Resolve', 'Ignore', 'Reopen', 'Unlock for 5 minutes']);
});

it('resolves an issue only after a step-up, and audits it', function () use ($issueAudits): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);
    $changes = ApmFakes::issues();

    $page = Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class)
        ->assertSee('Unlock for 5 minutes')
        ->assertDontSee('Resolve')
        ->call('setStatus', 'resolved')
        ->assertSet('message', (new StepUpRequired)->getMessage());

    expect($changes->getArrayCopy())->toBe([]);

    $page->set('stepUpCode', $this->currentTotpCode($user))->call('confirmStepUp')
        ->assertSee(['Resolve', 'Ignore'])
        ->call('setStatus', 'resolved')
        ->assertSet('message', 'Marked resolved.');

    expect($changes->getArrayCopy())->toBe([['shop', 7, 'resolved', (string) $user->getAuthIdentifier(), $user->name]]);

    $audits = $issueAudits();

    expect($audits)->toHaveCount(2)
        ->and($audits[0]->status)->toBe(AuditStatus::Refused->value)
        ->and($audits[1]->status)->toBe(AuditStatus::Succeeded->value)
        ->and($audits[1]->finished_at)->not->toBeNull()
        ->and($audits[1]->target)->toBe('shop#7')
        ->and($audits[1]->details)->toBe(['to' => 'resolved', 'app' => 'self'])
        ->and($audits[1]->step_up_method)->toBe('totp')
        ->and($audits[1]->user_id)->toBe((string) $user->getAuthIdentifier());
});

it('records the write as pending before it runs', function () use ($issueAudits): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);
    $this->steppedUp($user);
    ApmFakes::issues();

    $seen = new ArrayObject;
    $fake = app(IssueStatus::class);
    app()->instance(IssueStatus::class, new class($fake, $seen, $issueAudits) extends IssueStatus
    {
        public function __construct(private readonly IssueStatus $inner, private readonly ArrayObject $seen, private readonly Closure $audits) {}

        public function changeBy(string $environment, int $id, string $status, string $userId, ?string $userName, array $meta = []): ?string
        {
            $this->seen[] = ($this->audits)()->pluck('status')->all();

            return $this->inner->changeBy($environment, $id, $status, $userId, $userName, $meta);
        }
    });

    Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class)->call('setStatus', 'ignored')->assertSet('message', 'Marked ignored.');

    expect($seen->getArrayCopy())->toBe([[AuditStatus::Pending->value]])
        ->and($issueAudits()->pluck('status')->all())->toBe([AuditStatus::Succeeded->value]);
});

it('refuses a status change without operate, without a step-up, or to a status that does not exist', function () use ($issueAudits): void {
    $changes = ApmFakes::issues();

    // Without operate (stepped up all the same).
    $viewer = $this->actingAsVerifiedOperator();
    $this->steppedUp($viewer);

    Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class)
        ->call('setStatus', 'resolved')
        ->assertSet('message', 'This needs the infra_ops.operate permission.');

    // With operate, without a step-up.
    $operator = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate'], email: 'operate@example.test');

    Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class)
        ->call('setStatus', 'resolved')
        ->assertSet('message', (new StepUpRequired)->getMessage());

    // Stepped up, to a status that does not exist.
    $this->steppedUp($operator);

    Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class)
        ->call('setStatus', 'deleted')
        ->assertSet('message', 'There is no such issue status.');

    $audits = $issueAudits();

    expect($changes->getArrayCopy())->toBe([])
        ->and($audits)->toHaveCount(3)
        ->and($audits->pluck('status')->unique()->all())->toBe([AuditStatus::Refused->value])
        ->and($audits->pluck('details.reason')->all())->toBe([
            'This needs the infra_ops.operate permission.',
            (new StepUpRequired)->getMessage(),
            'There is no such issue status.',
        ])
        ->and($audits[2]->details)->not->toHaveKey('to')
        ->and($audits[2]->details['app'])->toBe('self');
});

it('renders each breakdown page with its counters, chart and groups', function (string $page, string $name): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::breakdown($name);

    Livewire::test($page)
        ->assertOk()
        ->assertSee([$name, (new $page)->breakdown()->heading]);
})->with([
    [Jobs::class, 'Shop\Jobs\SettleOrder'],
    [Commands::class, 'php artisan horizon:snapshot'],
    [ScheduledTasks::class, 'nightowl:prune'],
    [Queries::class, 'select * from "customers"'],
    [CacheKeys::class, 'shop:settings:*'],
    [OutgoingRequests::class, 'api.payments.example'],
]);

it('lists every Application page in the menu, in order', function (): void {
    $this->actingAsVerifiedOperator();
    ApmFakes::overview();

    $this->get('/ops/self/application')->assertOk()->assertSeeInOrder(['Overview', 'Requests', 'Issues', 'Jobs', 'Commands', 'Scheduled tasks', 'Queries', 'Cache', 'Outgoing requests']);

    $fleet = array_search(Fleet::class, ConsolePanelProvider::Pages, true);
    $apm = array_slice(ConsolePanelProvider::Pages, $fleet + 1);

    expect($fleet)->toBe(array_search(Apps::class, ConsolePanelProvider::Pages, true) + 1);

    expect($apm)->toBe([
        ApplicationOverview::class, Requests::class, RouteDetail::class, RequestTimeline::class, Issues::class, IssueDetail::class,
        Jobs::class, Commands::class, ScheduledTasks::class, Queries::class, CacheKeys::class, OutgoingRequests::class,
    ]);
});
