<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Agent\ActOutcome;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/** A failed_jobs table (uuid schema) on the test connection, used by queue.failer. */
$useFailedJobsTable = static function (): void {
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
};

/** One failed job, logged through the failer; its id. */
$failJob = static fn (): string => (string) app('queue.failer')->log(
    'sync',
    'default',
    (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => []]),
    new RuntimeException('failed'),
);

beforeEach(function (): void {
    $this->bootAgent();
    Queue::fake();
});

describe('local failed-job acts', function () use ($useFailedJobsTable, $failJob): void {
    beforeEach(function () use ($useFailedJobsTable): void {
        $useFailedJobsTable();
    });

    it('retries an existing failed job in-process without an audit row', function () use ($failJob): void {
        $id = $failJob();

        $outcome = app(AppActs::class)->retryFailedJob($id, null);

        expect($outcome->state)->toBe('ok')
            ->and($outcome->status)->toBe(200)
            ->and($outcome->data)->toBe(['retried' => $id])
            ->and(app('queue.failer')->find($id))->toBeNull()
            ->and(AuditEntry::query()->count())->toBe(0);
    });

    it('refuses an unknown id without an audit row', function (): void {
        $outcome = app(AppActs::class)->retryFailedJob((string) Str::uuid(), null);

        expect($outcome->state)->toBe('refused')
            ->and($outcome->status)->toBe(404)
            ->and($outcome->message)->toBe('No failed job with that id.')
            ->and(AuditEntry::query()->count())->toBe(0);
    });

    it('refuses a malformed id without asking the failer', function (string $id): void {
        app()->instance('queue.failer', new class
        {
            public function find(mixed $id): never
            {
                throw new LogicException('The failer was asked.');
            }
        });

        $outcome = app(AppActs::class)->retryFailedJob($id, null);

        expect($outcome->state)->toBe('refused')
            ->and($outcome->status)->toBe(422)
            ->and($outcome->message)->toBe('Not a failed job id.')
            ->and(AuditEntry::query()->count())->toBe(0);
    })->with(['a/b', '../x']);
});

describe('local cache forget', function (): void {
    it('refuses a reserved key and keeps it', function (): void {
        Cache::put('ops-agent:nonce:x', true);

        $outcome = app(AppActs::class)->forgetCacheKey('ops-agent:nonce:x', null);

        expect($outcome->state)->toBe('refused')
            ->and($outcome->status)->toBe(422)
            ->and($outcome->message)->toBe('Not a key this agent forgets.')
            ->and(Cache::has('ops-agent:nonce:x'))->toBeTrue()
            ->and(AuditEntry::query()->count())->toBe(0);
    });

    it('forgets an ordinary key', function (): void {
        Cache::put('report:1', 'x');

        $outcome = app(AppActs::class)->forgetCacheKey('report:1', null);

        expect($outcome->state)->toBe('ok')
            ->and($outcome->data)->toBe(['forgotten' => true, 'existed' => true])
            ->and(Cache::has('report:1'))->toBeFalse()
            ->and(AuditEntry::query()->count())->toBe(0);
    });
});

it('names what is wrong with a cache key', function (mixed $key, string $problem): void {
    expect(AppActs::cacheKeyProblem($key))->toBe($problem);
})->with([
    'null' => [null, 'not a string'],
    'empty' => ['', 'empty'],
    '251 characters' => [str_repeat('k', 251), 'too long'],
    'a newline' => ["a\nb", 'control characters'],
]);

it('redacts, scrubs and names only the command in a run view', function (): void {
    config(['database.connections.testing.password' => SECRET.'-db']);
    $run = ArtisanRun::query()->create([
        'command_line' => 'about --only=x',
        'status' => ArtisanRunStatus::Succeeded,
        'exit_code' => 0,
        'output' => 'connected '.SECRET.'-db',
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $view = AppActs::runView($run, app(LogRedactor::class), app(SecretScrubber::class));

    expect($view['command'])->toBe('about')
        ->and($view['output'])->not->toContain(SECRET)
        ->and($view['output'])->toBe('connected [redacted]')
        ->and(array_keys($view))->toBe(['id', 'command', 'status', 'exit_code', 'output', 'started_at', 'finished_at']);
});

it('gives bodies equal to the agent\'s JSON answers', function (ActOutcome $outcome, array $expected, int $status): void {
    $response = AgentResponse::act($outcome);

    expect($outcome->body())->toBe($expected)
        ->and(json_decode((string) $response->getContent(), true))->toBe($expected)
        ->and($response->getStatusCode())->toBe($status)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'ok' => [ActOutcome::ok(['run' => 1], 202), ['state' => 'ok', 'data' => ['run' => 1]], 202],
    'refused with data' => [ActOutcome::refused('No.', 403, ['why' => 'x']), ['state' => 'refused', 'message' => 'No.', 'data' => ['why' => 'x']], 403],
    'refused' => [ActOutcome::refused('No.', 422), ['state' => 'refused', 'message' => 'No.'], 422],
    'failed' => [ActOutcome::failed('Broke.'), ['state' => 'failed', 'message' => 'Broke.'], 409],
]);
