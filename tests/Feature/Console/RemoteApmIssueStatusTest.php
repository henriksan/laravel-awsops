<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as ClientRequest;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\AppConnections;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Filament\Pages\Apm\IssueDetail;
use LaravelAwsOps\Fleet\FleetCallRefused;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use Livewire\Livewire;

// An issue's status on any app through AppWrites: a paired app receives a
// signed act:apm call with the operator and the step-up and audits it on
// its side; this console's own app runs the same act in-process. The
// member plays inside the test app, so it shares the faked NightOwl write.

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet();
    config([
        'ops.apm.connection' => 'nightowl',
        'ops.apm.write_connection' => 'nightowl_writer',
        'ops.apm.environments' => ['shop'],
    ]);
    $this->changes = ApmFakes::issues();

    $this->m = $this->member();
    $this->registerApp($this->m, 'portal', ['read', 'apm', 'act:apm']);
    $this->user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);
    $this->steppedUp($this->user);

    $this->sent = [];
    $this->m->observe = function (array $answer, ClientRequest $request): void {
        $this->sent[] = $request;
    };
});

$rows = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->get();

/** Change issue 7 of shop on $connection through the guard, as IssueDetail does. */
$setStatus = static fn (AppConnection $connection, string $status = 'resolved', int $id = 7): ActResult => app(AppWrites::class)->perform(
    $connection,
    AuditAction::IssueStatusChanged,
    ConsolePermission::Operate,
    target: "shop#{$id}",
    details: ['to' => $status],
    act: static fn (OperatorAct $act): ActResult => $connection->setIssueStatus('shop', $id, $status, $act),
);

it('resolves an issue on a paired app through AppWrites, audited on both sides', function () use ($rows, $setStatus): void {
    $at = now()->getTimestamp();

    $result = $setStatus(app(AppConnections::class)->for('portal'));

    $consoleKey = app(AppKeys::class)->current()->keyId();
    $console = $rows(AuditAction::IssueStatusChanged)->sole();
    $agent = $rows(AuditAction::AgentApmIssueStatus)->sole();
    $request = $this->sent[0] ?? null;

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->message)->toBe("Changed the issue's status on Portal.")
        ->and($result->data)->toBe(['previous' => 'open', 'status' => 'resolved'])
        ->and($this->sent)->toHaveCount(1)
        ->and($request?->method())->toBe('POST')
        ->and(parse_url((string) $request?->url(), PHP_URL_PATH))->toBe('/ops-agent/v1/apm/issues/7/status')
        ->and($request?->header('Ops-Operator')[0] ?? null)->toBe(rawurlencode('Ada Operator'))
        ->and($request?->header('Ops-Step-Up')[0] ?? null)->toBe("totp:{$at}")
        ->and((string) ($request?->header('Signature-Input')[0] ?? ''))->toContain('"ops-step-up"')
        ->and($console->status)->toBe(AuditStatus::Succeeded->value)
        ->and($console->target)->toBe('shop#7')
        ->and($console->details)->toBe(['to' => 'resolved', 'app' => 'portal'])
        ->and($agent->status)->toBe(AuditStatus::Succeeded->value)
        ->and($agent->target)->toBe('shop#7')
        ->and($agent->user_id)->toBe('agent:'.substr($consoleKey, 0, 32))
        ->and($agent->details['scope'])->toBe('act:apm')
        ->and($agent->details['step_up_at'])->toBe($at)
        ->and($this->changes->getArrayCopy())->toBe([['shop', 7, 'resolved', 'agent:'.substr($consoleKey, 0, 32), 'Ada Operator']]);
});

it('refuses before sending when the registry does not grant act:apm', function () use ($rows, $setStatus): void {
    $billing = $this->member('billing.test');
    $this->registerApp($billing, 'billing', ['read', 'apm']);

    $result = $setStatus(app(AppConnections::class)->for('billing'));

    expect($result->isRefused())->toBeTrue()
        ->and($result->message)->toBe((new FleetCallRefused(FleetCallRefused::ScopeNotGranted, 'billing'))->getMessage())
        ->and($billing->paths)->toBe([])
        ->and($rows(AuditAction::IssueStatusChanged)->sole()->status)->toBe(AuditStatus::Refused->value)
        ->and($rows(AuditAction::AgentApmIssueStatus))->toHaveCount(0)
        ->and($this->changes->getArrayCopy())->toBe([]);
});

it('shows the agent\'s refusal when its cap leaves out act:apm', function () use ($rows, $setStatus): void {
    config(['ops.agent.scopes' => ['read', 'apm']]);

    $result = $setStatus(app(AppConnections::class)->for('portal'));

    $refused = $rows(AuditAction::AgentRefused)->sole();

    expect($result->isRefused())->toBeTrue()
        ->and($this->m->paths)->toBe(['/ops-agent/v1/apm/issues/7/status'])
        ->and($rows(AuditAction::IssueStatusChanged)->sole()->status)->toBe(AuditStatus::Refused->value)
        ->and($refused->details['scope'])->toBe('act:apm')
        ->and($rows(AuditAction::AgentApmIssueStatus))->toHaveCount(0)
        ->and($this->changes->getArrayCopy())->toBe([]);
});

it('refuses a negative id and an unknown status without sending', function (): void {
    $portal = app(AppConnections::class)->for('portal');
    $act = new OperatorAct('1', 'Ada Operator', 'totp', now()->getTimestamp(), 1);

    $negative = $portal->setIssueStatus('shop', -1, 'resolved', $act);
    $unknown = $portal->setIssueStatus('shop', 7, 'deleted', $act);

    expect($negative->isRefused())->toBeTrue()
        ->and($negative->message)->toBe('Not an issue id.')
        ->and($unknown->isRefused())->toBeTrue()
        ->and($unknown->message)->toBe(AppActs::NotAnIssueStatus)
        ->and($this->m->paths)->toBe([])
        ->and($this->changes->getArrayCopy())->toBe([]);
});

it('changes an issue of this console\'s own app in-process, with the operator, and writes no agent row', function () use ($rows, $setStatus): void {
    $result = $setStatus(app(AppConnections::class)->local(), 'ignored');

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->message)->toBe("Changed the issue's status on ".app(AppConnections::class)->local()->name().'.')
        ->and($result->data)->toBe(['previous' => 'open', 'status' => 'ignored'])
        ->and($this->changes->getArrayCopy())->toBe([['shop', 7, 'ignored', (string) $this->user->getAuthIdentifier(), 'Ada Operator']])
        ->and($this->m->paths)->toBe([])
        ->and($rows(AuditAction::IssueStatusChanged)->sole()->details)->toBe(['to' => 'ignored', 'app' => 'self'])
        ->and($rows(AuditAction::AgentApmIssueStatus))->toHaveCount(0);
});

it('offers issue status in a paired app\'s context only when the registry grants act:apm', function (): void {
    expect(app(AppConnections::class)->for('portal')->apmContext()->data['issue_status'])->toBeTrue();

    $billing = $this->member('billing.test');
    $this->registerApp($billing, 'billing', ['read', 'apm']);

    $context = app(AppConnections::class)->for('billing')->apmContext();

    // The agent itself offers it: a paired console is granted every scope there.
    expect($context->isOk())->toBeTrue()
        ->and($context->data['issue_status'])->toBeFalse()
        ->and($billing->paths)->toBe(['/ops-agent/v1/apm/context']);
});

it('resolves an issue on a paired app from its page', function () use ($rows): void {
    Filament::setCurrentPanel('ops');

    Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class, ['app' => 'portal'])
        ->assertSee(['Resolve', 'Ignore'])
        ->call('setStatus', 'resolved')
        ->assertSet('message', 'Marked resolved.');

    $console = $rows(AuditAction::IssueStatusChanged)->sole();

    expect($console->status)->toBe(AuditStatus::Succeeded->value)
        ->and($console->target)->toBe('shop#7')
        ->and($console->details)->toBe(['to' => 'resolved', 'app' => 'portal'])
        ->and($rows(AuditAction::AgentApmIssueStatus)->sole()->status)->toBe(AuditStatus::Succeeded->value)
        ->and($this->m->paths)->toContain('/ops-agent/v1/apm/issues/7/status')
        ->and($this->changes->getArrayCopy())->toHaveCount(1);
});

it('hides the status buttons when the paired app cannot change an issue\'s status', function (string $app) use ($rows): void {
    Filament::setCurrentPanel('ops');

    if ($app === 'portal') {
        // The paired app has no write connection.
        $this->m->config = ['ops.apm.write_connection' => null];
        $member = $this->m;
    } else {
        // The registry does not grant act:apm.
        $member = $this->member('billing.test');
        $this->registerApp($member, 'billing', ['read', 'apm']);
    }

    $page = Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class, ['app' => $app])
        ->assertSee('Insufficient funds')
        ->assertDontSee(['Resolve', 'Ignore', 'Reopen', 'Unlock for 5 minutes']);

    expect($page->instance()->offersStatusChanges())->toBeFalse();

    $page->call('setStatus', 'resolved')->assertSet('message', IssueStatus::NotConfigured);

    $refused = $rows(AuditAction::IssueStatusChanged)->sole();

    expect($refused->status)->toBe(AuditStatus::Refused->value)
        ->and($refused->details['reason'])->toBe(IssueStatus::NotConfigured)
        ->and(array_filter($member->paths, static fn (string $path): bool => str_ends_with($path, '/status')))->toBe([])
        ->and($rows(AuditAction::AgentApmIssueStatus))->toHaveCount(0)
        ->and($this->changes->getArrayCopy())->toBe([]);
})->with([
    'no write connection on the app' => ['portal'],
    'act:apm not granted' => ['billing'],
]);
