<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Agent\StepUpClaim;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/** A failed_jobs table on the test connection and one failed job in it; its id. */
$failedJob = static function (): string {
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

    return (string) app('queue.failer')->log(
        'sync',
        'default',
        (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => []]),
        new RuntimeException('failed'),
    );
};

it('parses a well-formed claim', function (): void {
    $claim = StepUpClaim::parse('passkey:1700000000');

    expect($claim)->toBeInstanceOf(StepUpClaim::class)
        ->and($claim?->method)->toBe('passkey')
        ->and($claim?->at)->toBe(1700000000)
        ->and($claim?->header())->toBe('passkey:1700000000');
});

it('rejects a malformed claim', function (string $header): void {
    expect(StepUpClaim::parse($header))->toBeNull();
})->with(['', 'totp', ':1', 'totp:99999999999999']);

it('records the claim in the agent audit row of a signed retry', function () use ($failedJob): void {
    $this->bootAgent();
    Queue::fake();
    $id = $failedJob();
    $at = now()->getTimestamp() - 10;

    $this->agentPost("v1/queues/failed/{$id}/retry", [], stepUp: "totp:{$at}")->assertOk();

    $row = AuditEntry::query()->where('action', AuditAction::AgentQueueRetry->value)->sole();

    expect($row->step_up_method)->toBe('totp')
        ->and($row->details['step_up_at'])->toBe($at)
        ->and(array_keys($row->details))->toBe(['job', 'step_up_at', 'console_key', 'scope', 'via']);
});

it('records no step-up for a signed act without a claim, which it refuses', function () use ($failedJob): void {
    $this->bootAgent();
    Queue::fake();
    $id = $failedJob();

    $this->agentPost("v1/queues/failed/{$id}/retry", [], stepUp: null)->assertForbidden();

    $row = AuditEntry::query()->where('action', AuditAction::AgentQueueRetry->value)->sole();

    expect($row->status)->toBe('refused')
        ->and($row->step_up_method)->toBeNull()
        ->and($row->details)->not->toHaveKey('step_up_at');
});
