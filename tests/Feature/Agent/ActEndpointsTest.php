<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Artisan\ArtisanCommandLine;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Artisan\RunArtisanCommand;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\AgentSigner;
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
    json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['secret' => SECRET]]),
    new RuntimeException('failed: '.SECRET),
);

$audits = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value);

/** A finished agent run owned by this console key (or this user_id). */
$agentRun = static function (KeyPair|string $owner, string $line, ?string $output = null): ArtisanRun {
    return ArtisanRun::query()->create([
        'user_id' => is_string($owner) ? $owner : 'agent:'.substr($owner->keyId(), 0, 32),
        'user_email' => 'Operator One',
        'command_line' => $line,
        'status' => ArtisanRunStatus::Succeeded,
        'exit_code' => 0,
        'output' => $output,
        'started_at' => now(),
        'finished_at' => now(),
    ]);
};

describe('failed jobs', function () use ($useFailedJobsTable, $failJob, $audits): void {
    beforeEach(function () use ($useFailedJobsTable): void {
        $this->bootAgent();
        $useFailedJobsTable();
        Queue::fake();
    });

    it('retries a failed job and audits it', function () use ($failJob, $audits): void {
        $id = $failJob();

        $response = $this->agentPost("v1/queues/failed/{$id}/retry", []);

        $response->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['retried' => $id]]);
        $this->assertAgentSigned($response);
        expect(Queue::pushedRaw())->toHaveCount(1)
            ->and(app('queue.failer')->find($id))->toBeNull()
            ->and($response->getContent())->not->toContain(SECRET);

        $row = $audits(AuditAction::AgentQueueRetry)->sole();
        expect($row->status)->toBe('succeeded')
            ->and($row->finished_at)->not->toBeNull()
            ->and($row->target)->toBe($id)
            ->and($row->user_email)->toBe('Operator One')
            ->and($row->details['console_key'])->toBe($this->consoleKey->keyId())
            ->and($row->details['scope'])->toBe('act:queues')
            ->and($row->details['job'])->toBe('App\Jobs\Ship');
    });

    it('answers 404 for an unknown failed job', function () use ($audits): void {
        $this->agentPost('v1/queues/failed/'.Str::uuid().'/retry', [])
            ->assertNotFound()->assertJsonPath('state', 'refused');

        $row = $audits(AuditAction::AgentQueueRetry)->sole();
        expect($row->status)->toBe('failed')
            ->and($row->details['reason'])->toBe('not found')
            ->and(Queue::pushedRaw())->toHaveCount(0);
    });

    it('forgets a failed job', function () use ($failJob, $audits): void {
        $id = $failJob();

        $this->agentPost("v1/queues/failed/{$id}/forget", [])
            ->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['forgotten' => $id]]);

        expect(app('queue.failer')->find($id))->toBeNull()
            ->and($audits(AuditAction::AgentQueueForget)->sole()->status)->toBe('succeeded');
    });

    it('refuses a malformed failed-job id', function (): void {
        $this->agentPost('v1/queues/failed/a%20b/retry', [])->assertNotFound();

        expect(AuditEntry::query()->count())->toBe(0);
    });
});

describe('cache', function () use ($audits): void {
    beforeEach(function (): void {
        $this->bootAgent();
    });

    it('forgets one cache key', function () use ($audits): void {
        Cache::put('report:1', 'x');
        Cache::put('report:2', 'y');

        $response = $this->agentPost('v1/cache/forget', ['key' => 'report:1']);

        $response->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['forgotten' => true, 'existed' => true]]);
        $this->assertAgentSigned($response);
        expect($response->getContent())->not->toContain('report:1')
            ->and(Cache::has('report:1'))->toBeFalse()
            ->and(Cache::get('report:2'))->toBe('y');

        $row = $audits(AuditAction::AgentCacheForget)->sole();
        expect($row->status)->toBe('succeeded')
            ->and($row->target)->toBe('report:1')
            ->and($row->details['existed'])->toBeTrue()
            ->and($row->details['scope'])->toBe('act:cache');
    });

    it('refuses reserved and malformed cache keys', function (mixed $body) use ($audits): void {
        // A request whose nonce this agent has recorded.
        $url = $this->agentUrl('v1/health');
        $headers = AgentSigner::headers($this->consoleKey, 'GET', $url);
        $this->agentSend('GET', $url, $headers)->assertOk();
        Cache::put('ops-agent:nonce:abc', true);
        Cache::put('keep', 'v');

        $this->agentPost('v1/cache/forget', $body)->assertStatus(422)
            ->assertExactJson(['state' => 'refused', 'message' => 'Not a key this agent forgets.']);

        expect($audits(AuditAction::AgentCacheForget)->where('status', 'refused')->count())->toBe(1)
            ->and($audits(AuditAction::AgentCacheForget)->count())->toBe(1)
            ->and(Cache::has('ops-agent:nonce:abc'))->toBeTrue()
            ->and(Cache::get('keep'))->toBe('v');
        $this->agentSend('GET', $url, $headers)->assertStatus(401);
    })->with([
        'reserved' => [['key' => 'ops-agent:nonce:abc']],
        'empty' => [['key' => '']],
        'too long' => [['key' => str_repeat('k', 251)]],
        'control characters' => [['key' => "a\nb"]],
        'not a string' => [['key' => 123]],
        'missing' => [['other' => 'x']],
    ]);
});

describe('artisan', function () use ($audits, $agentRun): void {
    beforeEach(function (): void {
        $this->bootAgent();
    });

    it('queues an allow-listed command for the agent list and audits it', function () use ($audits): void {
        Queue::fake();

        $response = $this->agentPost('v1/artisan', ['command' => 'about --only=environment']);

        $response->assertStatus(202)->assertJsonPath('state', 'ok');
        $this->assertAgentSigned($response);
        expect(array_keys($response->json('data')))->toBe(['run', 'status'])
            ->and($response->getContent())->not->toContain('--only');

        $run = ArtisanRun::query()->sole();
        $entry = $audits(AuditAction::AgentArtisanRun)->sole();
        expect($run->user_id)->toMatch('/^agent:[0-9a-f]{32}$/')
            ->and($run->user_id)->toBe('agent:'.substr($this->consoleKey->keyId(), 0, 32))
            ->and($run->user_email)->toBe('Operator One')
            ->and($run->status)->toBe(ArtisanRunStatus::Queued)
            ->and($response->json('data.run'))->toBe($run->id)
            ->and($entry->status)->toBe('pending')
            ->and($entry->details['run'])->toBe($run->id);
        Queue::assertPushed(RunArtisanCommand::class, fn (RunArtisanCommand $job): bool => $job->allowList === ArtisanCommandLine::AgentAllowList
            && $job->auditId === $entry->id
            && $job->runId === $run->id);
    });

    it('applies the same rules as the console\'s Artisan page', function (string $line, string $message, array $allowed) use ($audits): void {
        Queue::fake();
        config(['ops.agent.artisan.allowed' => $allowed]);

        $response = $this->agentPost('v1/artisan', ['command' => $line]);

        $response->assertStatus(422)->assertJsonPath('state', 'refused');
        expect($response->json('message'))->toStartWith($message)
            ->and($audits(AuditAction::AgentArtisanRun)->where('status', 'refused')->count())->toBe(1)
            ->and($audits(AuditAction::AgentArtisanRun)->sole()->target)->toBeNull()
            ->and(ArtisanRun::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    })->with([
        'refused even when allowed' => ['db:wipe', 'Refused: ', ['about', 'db:wipe']],
        'not on the agent list' => ['migrate', 'Not allowed: migrate is not on ops.agent.artisan.allowed.', ['about']],
        'not registered' => ['nosuch:command', 'No such command', ['about', 'nosuch:command']],
        'a shell command' => ['rm -rf', 'Not allowed: rm is not on ops.agent.artisan.allowed.', ['about']],
        'too long' => ['about '.str_repeat('x', 995), 'The command line is too long.', ['about']],
    ]);

    it('keeps the console and agent allow-lists apart', function (): void {
        Queue::fake();
        config(['ops.console.artisan.allowed' => ['route:list']]);

        $this->agentPost('v1/artisan', ['command' => 'route:list'])->assertStatus(422)
            ->assertJsonPath('message', 'Not allowed: route:list is not on ops.agent.artisan.allowed.');

        expect(ArtisanCommandLine::parse('route:list'))->toBeInstanceOf(ArtisanCommandLine::class)
            ->and(ArtisanCommandLine::parse('about', 'ops.console.secrets'))->toBe('Not allowed: unknown allow-list.')
            ->and(ArtisanCommandLine::allowed('app.key'))->toBe([])
            ->and(ArtisanCommandLine::parse('route:list', ArtisanCommandLine::AgentAllowList))
            ->toBe('Not allowed: route:list is not on ops.agent.artisan.allowed.');
    });

    it('settles the agent\'s pending row when the job runs', function () use ($audits): void {
        Queue::fake();
        Process::fake(['*' => Process::result('Done', exitCode: 0)]);
        $this->agentPost('v1/artisan', ['command' => 'about'])->assertStatus(202);
        $run = ArtisanRun::query()->sole();
        $entry = $audits(AuditAction::AgentArtisanRun)->sole();

        (new RunArtisanCommand($run->id, $entry->id, ArtisanCommandLine::AgentAllowList))->handle();

        expect($run->fresh()->status)->toBe(ArtisanRunStatus::Succeeded)
            ->and($entry->fresh()->status)->toBe('succeeded')
            ->and($entry->fresh()->finished_at)->not->toBeNull()
            ->and($audits(AuditAction::ArtisanRun)->count())->toBe(0)
            ->and($audits(AuditAction::AgentArtisanRun)->count())->toBe(1);

        $this->agentPost('v1/artisan', ['command' => 'about'])->assertStatus(202);
        $second = ArtisanRun::query()->latest('id')->first();
        $secondEntry = $audits(AuditAction::AgentArtisanRun)->latest('id')->first();
        config(['ops.agent.artisan.allowed' => ['migrate:status']]);

        (new RunArtisanCommand($second->id, $secondEntry->id, ArtisanCommandLine::AgentAllowList))->handle();

        expect($second->fresh()->status)->toBe(ArtisanRunStatus::Failed)
            ->and($second->fresh()->output)->toStartWith('Not run:')
            ->and($secondEntry->fresh()->status)->toBe('failed');
    });

    it('fails a run whose allow-list is unknown', function (): void {
        Process::fake();
        $run = ArtisanRun::query()->create(['command_line' => 'about', 'status' => ArtisanRunStatus::Queued]);

        (new RunArtisanCommand($run->id, null, 'app.key'))->handle();

        Process::assertNothingRan();
        expect($run->fresh()->status)->toBe(ArtisanRunStatus::Failed)
            ->and($run->fresh()->output)->toBe('Not run: unknown allow-list.');
    });

    it('reads a job queued before this sprint as a console run', function (): void {
        $old = unserialize(sprintf('O:%d:"%s":2:{s:5:"runId";i:1;s:7:"auditId";i:2;}', strlen(RunArtisanCommand::class), RunArtisanCommand::class));

        expect($old)->toBeInstanceOf(RunArtisanCommand::class)
            ->and($old->allowList)->toBe(ArtisanCommandLine::ConsoleAllowList)
            ->and($old->runId)->toBe(1)
            ->and($old->auditId)->toBe(2)
            ->and((new ReflectionClass(RunArtisanCommand::class))->newInstanceWithoutConstructor()->allowList)->toBe(ArtisanCommandLine::ConsoleAllowList)
            ->and(unserialize(serialize(new RunArtisanCommand(1, 2, ArtisanCommandLine::AgentAllowList)))->allowList)->toBe(ArtisanCommandLine::AgentAllowList);
    });

    it('shows only this console key\'s runs, by command name, redacted', function () use ($agentRun): void {
        $run = $agentRun($this->consoleKey, 'about --only=environment', "Environment ok\npassword=hunter2hunter2\n{\"token\":\"abc123abc123\"}");

        $response = $this->agentGet("v1/artisan/{$run->id}");

        $response->assertOk();
        $this->assertAgentSigned($response);
        expect(array_keys($response->json('data')))->toBe(['id', 'command', 'status', 'exit_code', 'output', 'started_at', 'finished_at'])
            ->and($response->json('data.command'))->toBe('about')
            ->and($response->json('data.status'))->toBe('succeeded')
            ->and($response->json('data.started_at'))->toBe($run->started_at->toIso8601String())
            ->and($response->json('data.output'))->toContain('[redacted]')
            ->and($response->getContent())->not->toContain('--only')
            ->not->toContain('hunter2hunter2')
            ->not->toContain('abc123abc123');

        $other = $agentRun('agent:'.str_repeat('0', 32), 'about', 'x');
        $console = ArtisanRun::query()->create(['command_line' => 'about', 'status' => ArtisanRunStatus::Succeeded]);

        $this->agentGet("v1/artisan/{$other->id}")->assertNotFound()->assertJsonPath('state', 'refused');
        $this->agentGet("v1/artisan/{$console->id}")->assertNotFound();
        expect(AuditEntry::query()->count())->toBe(0);
    });

    it('masks configured secrets a command prints bare', function () use ($agentRun): void {
        $shipped = config('ops.secrets.sensitive_patterns');
        config([
            'database.connections.testing.password' => SECRET.'-db',
            'ops.secrets.sensitive_patterns' => [...$shipped, 'BANANA'],
            'services.acme.banana_code' => 'yellow-curve-4242',
        ]);
        $this->setOpsEnv('ACME_API_TOKEN', 'tok-'.SECRET);
        $this->setOpsEnv('ACME_BANANA_CODE', 'banana-env-98765');
        $run = $agentRun($this->consoleKey, 'about', "connected s3cr3t-VALUE_123-db\ncode yellow-curve-4242\nusing tok-s3cr3t-VALUE_123\nenv banana-env-98765");

        $response = $this->agentGet("v1/artisan/{$run->id}")->assertOk();

        expect($response->json('data.output'))->toBe("connected [redacted]\ncode [redacted]\nusing [redacted]\nenv [redacted]");
        foreach ([SECRET, 'yellow-curve-4242', 'banana-env-98765'] as $value) {
            expect($response->getContent())->not->toContain($value);
        }

        // Positive control: without the custom pattern the banana values show.
        config(['ops.secrets.sensitive_patterns' => $shipped]);

        $control = $this->agentGet("v1/artisan/{$run->id}")->assertOk();

        expect($control->json('data.output'))->toContain('yellow-curve-4242')
            ->toContain('banana-env-98765')
            ->and($control->getContent())->not->toContain(SECRET);
    });

    it('keeps configured secrets out of echoed command lines', function (): void {
        Queue::fake();
        config(['database.connections.testing.password' => SECRET.'-db']);

        $queued = $this->agentPost('v1/artisan', ['command' => 'about --only='.SECRET.'-db']);

        $queued->assertStatus(202);
        expect($queued->getContent())->not->toContain(SECRET);
        $this->agentGet('v1/artisan/'.$queued->json('data.run'))->assertOk()
            ->assertDontSee(SECRET, false);

        config(['services.acme.secret' => 'zebra-crossing-seventy']);

        $refused = $this->agentPost('v1/artisan', ['command' => 'zebra-crossing-seventy']);

        $refused->assertStatus(422)
            ->assertJsonPath('message', 'Not allowed: [redacted] is not on ops.agent.artisan.allowed.');
        expect($refused->getContent())->not->toContain('zebra-crossing-seventy');
    });
});

describe('step-up claim', function () use ($useFailedJobsTable, $failJob, $audits, $agentRun): void {
    beforeEach(function (): void {
        $this->bootAgent();
        Queue::fake();
    });

    it('refuses a retry without a step-up claim', function () use ($useFailedJobsTable, $failJob, $audits): void {
        $useFailedJobsTable();
        $id = $failJob();

        $response = $this->agentPost("v1/queues/failed/{$id}/retry", [], stepUp: null);

        $response->assertForbidden()
            ->assertExactJson(['state' => 'refused', 'message' => 'This act needs a step-up on the console.']);
        $this->assertAgentSigned($response);
        expect(app('queue.failer')->find($id))->not->toBeNull()
            ->and(Queue::pushedRaw())->toHaveCount(0);

        $row = $audits(AuditAction::AgentQueueRetry)->sole();
        expect($row->status)->toBe('refused')
            ->and($row->details['reason'])->toBe('step-up required')
            ->and($row->step_up_method)->toBeNull();
    });

    it('refuses a forget without a step-up claim', function () use ($useFailedJobsTable, $failJob, $audits): void {
        $useFailedJobsTable();
        $id = $failJob();

        $this->agentPost("v1/queues/failed/{$id}/forget", [], stepUp: null)->assertForbidden()
            ->assertExactJson(['state' => 'refused', 'message' => 'This act needs a step-up on the console.']);

        $row = $audits(AuditAction::AgentQueueForget)->sole();
        expect(app('queue.failer')->find($id))->not->toBeNull()
            ->and($row->status)->toBe('refused')
            ->and($row->details['reason'])->toBe('step-up required');
    });

    it('refuses a cache forget without a step-up claim', function () use ($audits): void {
        Cache::put('report:1', 'x');

        $this->agentPost('v1/cache/forget', ['key' => 'report:1'], stepUp: null)->assertForbidden()
            ->assertExactJson(['state' => 'refused', 'message' => 'This act needs a step-up on the console.']);

        $row = $audits(AuditAction::AgentCacheForget)->sole();
        expect(Cache::get('report:1'))->toBe('x')
            ->and($row->status)->toBe('refused')
            ->and($row->details['reason'])->toBe('step-up required');
    });

    it('refuses an artisan run without a step-up claim', function () use ($audits): void {
        $this->agentPost('v1/artisan', ['command' => 'about'], stepUp: null)->assertForbidden()
            ->assertExactJson(['state' => 'refused', 'message' => 'This act needs a step-up on the console.']);

        $row = $audits(AuditAction::AgentArtisanRun)->sole();
        expect(ArtisanRun::query()->count())->toBe(0)
            ->and($row->status)->toBe('refused')
            ->and($row->details['reason'])->toBe('step-up required');
        Queue::assertNotPushed(RunArtisanCommand::class);
    });

    it('answers GET artisan/{run} without a claim, as a read', function () use ($agentRun): void {
        $run = $agentRun($this->consoleKey, 'about', 'Environment ok');

        $this->agentGet("v1/artisan/{$run->id}")->assertOk()
            ->assertJsonPath('state', 'ok')
            ->assertJsonPath('data.id', $run->id)
            ->assertJsonPath('data.command', 'about')
            ->assertJsonPath('data.output', 'Environment ok');
    });
});
