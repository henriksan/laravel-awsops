<?php

declare(strict_types=1);

use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/*
 * POST v1/apm/issues/{id}/status: scope act:apm, the console's step-up
 * claim, a fixed answer that never echoes the body, and an audit row on
 * this app (agent.apm_issue_status) with the console key as NightOwl's
 * activity user. The NightOwl write is faked (ApmFakes::issues()).
 */

$apmConfig = [
    'ops.apm.connection' => 'nightowl',
    'ops.apm.write_connection' => 'nightowl_writer',
    'ops.apm.environments' => ['shop', 'shop-staging'],
];

$audits = static fn () => AuditEntry::query()->where('action', AuditAction::AgentApmIssueStatus->value)->orderBy('id')->get();

beforeEach(function () use ($apmConfig): void {
    $this->bootAgent(config: $apmConfig);
    $this->changes = ApmFakes::issues();
});

it('resolves with act:apm and a step-up claim, and audits it on this app', function () use ($audits): void {
    $seen = new ArrayObject;
    $fake = app(IssueStatus::class);
    app()->instance(IssueStatus::class, new class($fake, $seen, $audits) extends IssueStatus
    {
        public function __construct(private readonly IssueStatus $inner, private readonly ArrayObject $seen, private readonly Closure $audits) {}

        public function changeBy(string $environment, int $id, string $status, string $userId, ?string $userName, array $meta = []): ?string
        {
            $this->seen[] = ($this->audits)()->pluck('status')->all();

            return $this->inner->changeBy($environment, $id, $status, $userId, $userName, $meta);
        }
    });

    $at = now()->getTimestamp();
    $response = $this->agentPost('v1/apm/issues/7/status', ['environment' => 'shop', 'status' => 'resolved'], stepUp: "totp:{$at}");

    $response->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['previous' => 'open', 'status' => 'resolved']]);
    $this->assertAgentSigned($response);

    $keyId = $this->consoleKey->keyId();
    expect($this->changes->getArrayCopy())->toBe([['shop', 7, 'resolved', 'agent:'.substr($keyId, 0, 32), 'Operator One']])
        ->and($seen->getArrayCopy())->toBe([['pending']]);

    $row = $audits()->sole();
    expect($row->status)->toBe('succeeded')
        ->and($row->finished_at)->not->toBeNull()
        ->and($row->target)->toBe('shop#7')
        ->and($row->user_email)->toBe('Operator One')
        ->and($row->step_up_method)->toBe('totp')
        ->and($row->details)->toBe([
            'to' => 'resolved',
            'step_up_at' => $at,
            'console_key' => $keyId,
            'scope' => 'act:apm',
            'via' => 'agent',
        ]);
});

it('refuses without a step-up claim', function () use ($audits): void {
    $this->agentPost('v1/apm/issues/7/status', ['environment' => 'shop', 'status' => 'resolved'], stepUp: null)
        ->assertForbidden()
        ->assertExactJson(['state' => 'refused', 'message' => AppActs::StepUpRequired]);

    $row = $audits()->sole();
    expect($row->status)->toBe('refused')
        ->and($row->target)->toBe('shop#7')
        ->and($row->details['reason'])->toBe('step-up required')
        ->and($this->changes->getArrayCopy())->toBe([]);
});

it('refuses an apm-only key', function () use ($apmConfig, $audits): void {
    $this->bootAgent(grants: ['read', 'apm'], config: $apmConfig);
    $this->changes = ApmFakes::issues();

    $response = $this->agentPost('v1/apm/issues/7/status', ['environment' => 'shop', 'status' => 'resolved']);

    $response->assertForbidden()->assertJsonPath('state', 'refused');
    $this->assertAgentSigned($response);

    $row = AuditEntry::query()->where('action', AuditAction::AgentRefused->value)->sole();
    expect($row->details['scope'])->toBe('act:apm')
        ->and($audits())->toHaveCount(0)
        ->and($this->changes->getArrayCopy())->toBe([]);
});

it('refuses bad input with 422 and a fixed message, never echoing it', function (string|array $body, string $message, string $reason, ?string $target) use ($audits): void {
    $response = $this->agentPost('v1/apm/issues/7/status', $body);

    $response->assertStatus(422)->assertExactJson(['state' => 'refused', 'message' => $message]);

    foreach (['deleted', 'other', 'not json'] as $input) {
        expect($response->getContent())->not->toContain($input);
    }

    $row = $audits()->sole();
    expect($row->status)->toBe('refused')
        ->and($row->details['reason'])->toBe($reason)
        ->and($row->target)->toBe($target)
        ->and($this->changes->getArrayCopy())->toBe([]);
})->with([
    'a bad status' => [['environment' => 'shop', 'status' => 'deleted'], AppActs::NotAnIssueStatus, 'not a status', 'shop#7'],
    'a bad environment' => [['environment' => 'other', 'status' => 'resolved'], 'Not an APM environment of this app.', 'not an environment', null],
    'a non-JSON body' => ['not json', 'Not an APM environment of this app.', 'not an environment', null],
    'missing fields' => [[], 'Not an APM environment of this app.', 'not an environment', null],
    'a missing status' => [['environment' => 'shop'], AppActs::NotAnIssueStatus, 'not a status', 'shop#7'],
]);

it('refuses with 409 when no write connection is configured', function () use ($audits): void {
    config(['ops.apm.write_connection' => null]);

    $this->agentPost('v1/apm/issues/7/status', ['environment' => 'shop', 'status' => 'resolved'])
        ->assertStatus(409)
        ->assertExactJson(['state' => 'refused', 'message' => IssueStatus::NotConfigured]);

    $row = $audits()->sole();
    expect($row->status)->toBe('refused')
        ->and($row->details['reason'])->toBe('not configured')
        ->and($this->changes->getArrayCopy())->toBe([]);
});

it('answers 404 failed for an issue that no longer exists', function () use ($audits): void {
    $this->agentPost('v1/apm/issues/8/status', ['environment' => 'shop', 'status' => 'ignored'])
        ->assertNotFound()
        ->assertExactJson(['state' => 'failed', 'message' => 'This issue no longer exists.']);

    $row = $audits()->sole();
    expect($row->status)->toBe('failed')
        ->and($row->target)->toBe('shop#8')
        ->and($this->changes->getArrayCopy())->toHaveCount(1);
});

it('answers 409 failed when the write throws, without the exception text', function () use ($audits): void {
    app()->instance(IssueStatus::class, new class extends IssueStatus
    {
        public function changeBy(string $environment, int $id, string $status, string $userId, ?string $userName, array $meta = []): ?string
        {
            throw new RuntimeException('SQLSTATE[42501]: permission denied for nightowl_issues');
        }
    });

    $response = $this->agentPost('v1/apm/issues/7/status', ['environment' => 'shop', 'status' => 'resolved']);

    $response->assertStatus(409)
        ->assertExactJson(['state' => 'failed', 'message' => 'The status could not be changed: the NightOwl database refused the write.']);
    expect($response->getContent())->not->toContain('SQLSTATE')
        ->and($audits()->sole()->status)->toBe('failed');
});

it('offers issue status in the context only to a key with act:apm', function () use ($apmConfig): void {
    $this->agentGet('v1/apm/context')->assertOk()->assertJsonPath('data.issue_status', true);

    $this->bootAgent(grants: ['read', 'apm'], config: $apmConfig);

    $this->agentGet('v1/apm/context')->assertOk()->assertJsonPath('data.issue_status', false);
});
