<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache as CacheFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\Pages\Cache;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use Livewire\Livewire;

// Acts on a paired app from its pages: the console guards them (Operate,
// a fresh step-up, its own audit row) and sends the operator and the
// step-up signed; the app audits its side.

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet();
    Queue::fake();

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
    $this->jobId = (string) app('queue.failer')->log('sync', 'default', (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'x', 'data' => []]), new RuntimeException('failed'));

    $this->m = $this->member();
    $this->portal = $this->registerApp($this->m, 'portal', ['read', 'act:queues', 'act:cache']);
    $this->user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);
    Filament::setCurrentPanel('ops');

    $this->sent = [];
    $this->m->observe = function (array $answer, ClientRequest $request): void {
        $this->sent[] = $request;
    };
});

$rows = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->get();

/** The POSTs portal received. */
$posts = static fn (array $sent): array => array_values(array_filter($sent, static fn (ClientRequest $request): bool => $request->method() === 'POST'));

$bothSides = static function (AuditAction $console, AuditAction $agent, string $target, int $at) use ($rows): void {
    $consoleRow = $rows($console)->sole();
    $agentRow = $rows($agent)->sole();
    $consoleKey = app(AppKeys::class)->current()->keyId();

    expect($consoleRow->user_id)->toBe((string) test()->user->getAuthIdentifier())
        ->and($consoleRow->target)->toBe($target)
        ->and($consoleRow->details['app'])->toBe('portal')
        ->and($consoleRow->step_up_method)->toBe('totp')
        ->and($consoleRow->status)->toBe(AuditStatus::Succeeded->value)
        ->and($agentRow->user_id)->toBe('agent:'.substr($consoleKey, 0, 32))
        ->and($agentRow->user_email)->toBe('Ada Operator')
        ->and($agentRow->step_up_method)->toBe('totp')
        ->and($agentRow->details['step_up_at'])->toBe($at)
        ->and($agentRow->status)->toBe(AuditStatus::Succeeded->value);
};

$signedProof = static function (ClientRequest $request, int $at): void {
    $input = (string) ($request->header('Signature-Input')[0] ?? '');

    expect($request->header('Ops-Operator')[0] ?? null)->toBe(rawurlencode('Ada Operator'))
        ->and($request->header('Ops-Step-Up')[0] ?? null)->toBe("totp:{$at}")
        ->and($input)->toContain('"ops-operator"')
        ->and($input)->toContain('"ops-step-up"');
};

it('retries a failed job on a remote app with the operator and step-up, audited on both sides', function () use ($posts, $bothSides, $signedProof): void {
    $this->steppedUp($this->user);
    $at = now()->getTimestamp();

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->assertSee('App\Jobs\Ship')
        ->call('retryFailedJob', $this->jobId)
        ->assertNotified('Done');

    $act = $posts($this->sent);

    expect($act)->toHaveCount(1)
        ->and(parse_url($act[0]->url(), PHP_URL_PATH))->toBe("/ops-agent/v1/queues/failed/{$this->jobId}/retry")
        ->and(app('queue.failer')->find($this->jobId))->toBeNull();
    $signedProof($act[0], $at);
    $bothSides(AuditAction::AppQueueRetry, AuditAction::AgentQueueRetry, $this->jobId, $at);
});

it('forgets a failed job on a remote app, audited on both sides', function () use ($posts, $bothSides, $signedProof): void {
    $this->steppedUp($this->user);
    $at = now()->getTimestamp();

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->call('forgetFailedJob', $this->jobId)
        ->assertNotified('Done');

    $act = $posts($this->sent);

    expect($act)->toHaveCount(1)
        ->and(parse_url($act[0]->url(), PHP_URL_PATH))->toBe("/ops-agent/v1/queues/failed/{$this->jobId}/forget")
        ->and(app('queue.failer')->find($this->jobId))->toBeNull();
    $signedProof($act[0], $at);
    $bothSides(AuditAction::AppQueueForget, AuditAction::AgentQueueForget, $this->jobId, $at);
});

it('forgets a cache key on a remote app, audited on both sides', function () use ($posts, $bothSides, $signedProof): void {
    CacheFacade::put('report:1', 'cached');
    $this->steppedUp($this->user);
    $at = now()->getTimestamp();

    Livewire::test(Cache::class, ['app' => 'portal'])
        ->set('forgetKey', 'report:1')
        ->call('forgetCacheKey')
        ->assertNotified('Done')
        ->assertSet('forgetKey', '');

    $act = $posts($this->sent);

    expect($act)->toHaveCount(1)
        ->and(parse_url($act[0]->url(), PHP_URL_PATH))->toBe('/ops-agent/v1/cache/forget')
        ->and(CacheFacade::has('report:1'))->toBeFalse();
    $signedProof($act[0], $at);
    $bothSides(AuditAction::AppCacheForget, AuditAction::AgentCacheForget, 'report:1', $at);
});

it('sends nothing without a step-up', function () use ($posts, $rows): void {
    Livewire::test(Queues::class, ['app' => 'portal'])
        ->call('retryFailedJob', $this->jobId)
        ->assertNotified(Notification::make()->title('Refused')->body((new StepUpRequired)->getMessage())->danger()->persistent());

    $console = $rows(AuditAction::AppQueueRetry)->sole();

    expect($posts($this->sent))->toBe([])
        ->and($console->status)->toBe(AuditStatus::Refused->value)
        ->and($console->user_id)->toBe((string) $this->user->getAuthIdentifier())
        ->and($rows(AuditAction::AgentQueueRetry))->toHaveCount(0)
        ->and(app('queue.failer')->find($this->jobId))->not->toBeNull();
});

it('refuses a scope the registry does not grant before sending', function () use ($posts, $rows): void {
    $this->portal->forceFill(['scopes' => ['read']])->save();
    $this->steppedUp($this->user);

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->call('retryFailedJob', $this->jobId)
        ->assertNotified(Notification::make()->title('Refused')->body('portal is not granted this scope in the registry.')->danger()->persistent());

    expect($posts($this->sent))->toBe([])
        ->and($rows(AuditAction::AppQueueRetry)->sole()->status)->toBe(AuditStatus::Refused->value)
        ->and($rows(AuditAction::AgentQueueRetry))->toHaveCount(0)
        ->and(app('queue.failer')->find($this->jobId))->not->toBeNull();
});

it('marks the app Untrusted on a forged answer and settles the console row Failed', function () use ($rows): void {
    $this->steppedUp($this->user);
    $page = Livewire::test(Queues::class, ['app' => 'portal']);

    $this->m->tamper = static function (array $a): array {
        $member = (string) HttpMessageSignature::signatureMember($a[2]['signature'][0]);
        $bytes = (string) HttpMessageSignature::signatureBytes($member);
        $bytes[0] = chr(ord($bytes[0]) ^ 0x01);
        $a[2]['signature'] = [HttpMessageSignature::signatureHeader($bytes)];

        return $a;
    };

    $page->call('retryFailedJob', $this->jobId)
        ->assertNotified('Failed');

    expect(OpsApp::query()->where('key', 'portal')->value('status'))->toBe(AppStatus::Untrusted)
        ->and($rows(AuditAction::AppQueueRetry)->sole()->status)->toBe(AuditStatus::Failed->value);
});

it('refuses a malformed job id without an audit target or a request', function () use ($posts, $rows): void {
    $this->steppedUp($this->user);

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->call('retryFailedJob', "../x\n")
        ->assertNotified(Notification::make()->title('Refused')->body('Not a failed job id.')->danger()->persistent());

    $row = $rows(AuditAction::AppQueueRetry)->sole();

    expect($posts($this->sent))->toBe([])
        ->and($row->status)->toBe(AuditStatus::Refused->value)
        ->and($row->target)->toBeNull();
});
