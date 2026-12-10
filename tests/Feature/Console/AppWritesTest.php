<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\AppConnections;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet();
    Queue::fake();
    config()->set('ops.fleet', ['timeout' => 2, 'read_retries' => 1, 'breaker' => ['failures' => 3, 'cooldown_seconds' => 30], 'cache_store' => null]);

    $this->m = $this->member();
    $this->registerApp($this->m, 'portal', ['read', 'act:queues', 'act:cache']);
    $this->portal = app(AppConnections::class)->for('portal');
    $this->writes = app(AppWrites::class);
});

/** Perform through the guard on portal with $act (and $check); console rows are app.cache_forget. */
$perform = static fn (Closure $act, ?Closure $check = null): ActResult => app(AppWrites::class)->perform(
    app(AppConnections::class)->for('portal'),
    AuditAction::AppCacheForget,
    ConsolePermission::Operate,
    'report:1',
    ['key_length' => 8],
    $act,
    $check,
);

$rows = static fn (AuditAction $action = AuditAction::AppCacheForget) => AuditEntry::query()->where('action', $action->value)->get();

it('refuses without the permission, before the check and the step-up', function () use ($perform, $rows): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.view']);
    $this->steppedUp($user);
    $called = [];

    $result = $perform(
        function () use (&$called): ActResult {
            $called[] = 'act';

            return ActResult::succeeded('done');
        },
        function () use (&$called): ?string {
            $called[] = 'check';

            return null;
        },
    );

    $row = $rows()->sole();

    expect($result->isRefused())->toBeTrue()
        ->and($result->message)->toBe('This needs the infra_ops.operate permission.')
        ->and($row->status)->toBe(AuditStatus::Refused->value)
        ->and($row->details['app'])->toBe('portal')
        ->and($row->details['reason'])->toBe('This needs the infra_ops.operate permission.')
        ->and($called)->toBe([]);
});

it('refuses on the check', function () use ($perform, $rows): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $this->steppedUp($user);
    $acted = false;

    $result = $perform(function () use (&$acted): ActResult {
        $acted = true;

        return ActResult::succeeded('done');
    }, static fn (): string => 'too long');

    expect($result->isRefused())->toBeTrue()
        ->and($result->message)->toBe('too long')
        ->and($rows()->sole()->status)->toBe(AuditStatus::Refused->value)
        ->and($rows()->sole()->details['reason'])->toBe('too long')
        ->and($acted)->toBeFalse();
});

it('refuses without a fresh step-up', function () use ($perform, $rows): void {
    $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $acted = false;

    $result = $perform(function () use (&$acted): ActResult {
        $acted = true;

        return ActResult::succeeded('done');
    });

    $message = (new StepUpRequired)->getMessage();

    expect($result->isRefused())->toBeTrue()
        ->and($result->message)->toBe($message)
        ->and($rows()->sole()->status)->toBe(AuditStatus::Refused->value)
        ->and($rows()->sole()->details['reason'])->toBe($message)
        ->and($acted)->toBeFalse()
        ->and($this->m->paths)->toBe([]);
});

it('performs once stepped up, with the operator and the session step-up', function () use ($perform, $rows): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $this->steppedUp($user);
    $at = now()->getTimestamp();
    $this->travel(40)->seconds();
    $seen = null;

    $result = $perform(function (OperatorAct $act) use (&$seen, $rows): ActResult {
        $seen = $act;
        expect($rows()->sole()->status)->toBe(AuditStatus::Pending->value);

        return ActResult::succeeded('done');
    });

    $row = $rows()->sole();

    expect($result->isSucceeded())->toBeTrue()
        ->and($row->status)->toBe(AuditStatus::Succeeded->value)
        ->and($row->step_up_method)->toBe('totp')
        ->and($row->details['app'])->toBe('portal')
        ->and($seen)->toBeInstanceOf(OperatorAct::class)
        ->and($seen->operatorId)->toBe((string) $user->getAuthIdentifier())
        ->and($seen->operatorName)->toBe('Ada Operator')
        ->and($seen->stepUpMethod)->toBe('totp')
        ->and($seen->stepUpAt)->toBe($at)
        ->and($seen->stepUpAt)->not->toBe(now()->getTimestamp())
        ->and($seen->auditEntryId)->toBe($row->id)
        ->and($seen->stepUpHeader())->toBe("totp:{$at}");
});

it('settles by the result', function (ActResult $result, string $status) use ($perform, $rows): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $this->steppedUp($user);

    $perform(static fn (): ActResult => $result);

    expect($rows()->sole()->status)->toBe($status);
})->with([
    'refused' => [fn () => ActResult::refused('no'), AuditStatus::Refused->value],
    'failed' => [fn () => ActResult::failed('broke'), AuditStatus::Failed->value],
    'settled later' => [fn () => ActResult::succeeded('queued', ['run' => 1], settledLater: true), AuditStatus::Pending->value],
]);

it('reports an act that throws and settles it failed', function () use ($perform, $rows): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $this->steppedUp($user);
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported): bool {
        $reported[] = $e;

        return false;
    });

    $result = $perform(static fn (): ActResult => throw new RuntimeException('boom'));

    expect($result->state)->toBe(ActResult::Failed)
        ->and($result->message)->toBe('The call failed unexpectedly: RuntimeException.')
        ->and($rows()->sole()->status)->toBe(AuditStatus::Failed->value)
        ->and($reported)->toHaveCount(1);
});

it('sends the operator and step-up on a remote act and is audited on both sides', function () use ($rows): void {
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
    $id = (string) app('queue.failer')->log('sync', 'default', (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'x', 'data' => []]), new RuntimeException('failed'));

    $user = $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $this->steppedUp($user);
    $at = now()->getTimestamp();
    $sent = null;
    $this->m->observe = static function (array $answer, ClientRequest $request) use (&$sent): void {
        $sent = $request;
    };

    $result = $this->writes->perform(
        $this->portal,
        AuditAction::AppQueueRetry,
        ConsolePermission::Operate,
        $id,
        [],
        fn (OperatorAct $act): ActResult => $this->portal->retryFailedJob($id, $act),
    );

    $input = (string) ($sent?->header('Signature-Input')[0] ?? '');
    $console = $rows(AuditAction::AppQueueRetry)->sole();
    $agent = $rows(AuditAction::AgentQueueRetry)->sole();
    $consoleKey = app(AppKeys::class)->current()->keyId();

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->message)->toBe("Retried failed job {$id} on Portal.")
        ->and($sent?->header('Ops-Operator')[0] ?? null)->toBe(rawurlencode('Ada Operator'))
        ->and($sent?->header('Ops-Step-Up')[0] ?? null)->toBe("totp:{$at}")
        ->and($input)->toContain('"ops-operator"')
        ->and($input)->toContain('"ops-step-up"')
        ->and($console->user_id)->toBe((string) $user->getAuthIdentifier())
        ->and($console->user_email)->toBe('Ada Operator')
        ->and($console->step_up_method)->toBe('totp')
        ->and($console->status)->toBe(AuditStatus::Succeeded->value)
        ->and($console->details['app'])->toBe('portal')
        ->and($agent->user_id)->toBe('agent:'.substr($consoleKey, 0, 32))
        ->and($agent->user_email)->toBe('Ada Operator')
        ->and($agent->step_up_method)->toBe('totp')
        ->and($agent->details['step_up_at'])->toBe($at)
        ->and($agent->details['via'])->toBe('agent')
        ->and($agent->status)->toBe(AuditStatus::Succeeded->value);
});

it('gives the step-up time while fresh and null after 301 s', function (): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.operate']);
    $this->steppedUp($user);
    $at = now()->getTimestamp();
    $stepUp = app(StepUp::class);

    expect($stepUp->confirmedAt($user))->toBe($at);

    $this->travel(301)->seconds();

    expect($stepUp->confirmedAt($user))->toBeNull();
});
