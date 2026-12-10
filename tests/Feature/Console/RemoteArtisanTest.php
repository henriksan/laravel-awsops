<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Queue;
use LaravelAwsOps\Artisan\ArtisanCommandLine;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Artisan\RunArtisanCommand;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\Pages\Artisan;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use Livewire\Livewire;

// Artisan on a paired app: the console guards the run (Artisan, a fresh
// step-up, its own audit row with the command name only) and sends it
// signed with the operator and the step-up; the app checks its own
// allow-list, audits its side and runs it. This console keeps its own
// local runs, history and cancel.

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet(['ops.agent.artisan.allowed' => ['about']]);
    Queue::fake();

    $this->m = $this->member();
    $this->portal = $this->registerApp($this->m, 'portal', ['read', 'act:artisan']);
    $this->user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.artisan']);
    Filament::setCurrentPanel('ops');

    $this->sent = [];
    $this->m->observe = function (array $answer, ClientRequest $request): void {
        $this->sent[] = $request;
    };
});

$rows = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->get();

/** The POSTs portal received. */
$posts = static fn (array $sent): array => array_values(array_filter($sent, static fn (ClientRequest $request): bool => $request->method() === 'POST'));

it('runs on the app with the operator and step-up, audited on both sides', function () use ($rows, $posts): void {
    $this->steppedUp($this->user);
    $at = now()->getTimestamp();

    $page = Livewire::test(Artisan::class, ['app' => 'portal'])
        ->set('commandLine', 'about')
        ->call('run')
        ->assertSet('error', null)
        ->assertSet('commandLine', '');

    $act = $posts($this->sent);
    $input = (string) ($act[0]->header('Signature-Input')[0] ?? '');

    expect($act)->toHaveCount(1)
        ->and(parse_url($act[0]->url(), PHP_URL_PATH))->toBe('/ops-agent/v1/artisan')
        ->and($act[0]->header('Ops-Operator')[0] ?? null)->toBe(rawurlencode('Ada Operator'))
        ->and($act[0]->header('Ops-Step-Up')[0] ?? null)->toBe("totp:{$at}")
        ->and($input)->toContain('"ops-operator"')
        ->and($input)->toContain('"ops-step-up"');

    $run = ArtisanRun::query()->sole();
    $consoleKey = app(AppKeys::class)->current()->keyId();

    expect($run->user_id)->toBe('agent:'.substr($consoleKey, 0, 32))
        ->and($run->command_line)->toBe('about');
    $page->assertSet('selectedRunId', $run->id)
        ->assertSet('remoteRunIds', [$run->id]);

    Queue::assertPushed(RunArtisanCommand::class, 1);
    Queue::assertPushed(RunArtisanCommand::class, fn (RunArtisanCommand $job): bool => $job->runId === $run->id
        && $job->allowList === ArtisanCommandLine::AgentAllowList);

    $console = $rows(AuditAction::ArtisanRun)->sole();
    $agent = $rows(AuditAction::AgentArtisanRun)->sole();

    expect($console->target)->toBe('about')
        ->and($console->user_id)->toBe((string) $this->user->getAuthIdentifier())
        ->and($console->details['app'])->toBe('portal')
        ->and($console->step_up_method)->toBe('totp')
        ->and($console->status)->toBe(AuditStatus::Succeeded->value)
        ->and($agent->target)->toBe('about')
        ->and($agent->status)->toBe(AuditStatus::Pending->value);
});

it('follows the run through the connection', function (): void {
    config(['database.connections.testing.password' => SECRET.'-db']);
    $this->steppedUp($this->user);

    $page = Livewire::test(Artisan::class, ['app' => 'portal'])
        ->set('commandLine', 'about')
        ->call('run');

    $run = ArtisanRun::query()->sole();
    $run->update([
        'status' => ArtisanRunStatus::Succeeded,
        'exit_code' => 0,
        'output' => 'connected '.SECRET.'-db',
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    // A new request reads the run again (each request reads it once).
    $page->call('$refresh')
        ->assertSee('connected')
        ->assertDontSee(SECRET)
        ->assertDontSeeHtml('wire:poll');

    $outcome = $page->instance()->remoteRun();

    expect($outcome)->not->toBeNull()
        ->and($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data['status'])->toBe('succeeded')
        ->and($outcome->data['command'])->toBe('about')
        ->and($outcome->data['output'])->toContain('connected')
        ->and($outcome->data['output'])->not->toContain(SECRET);
});

it('never records refused arguments on the console', function () use ($rows): void {
    $this->steppedUp($this->user);
    $line = 'migrate:fresh --seed --force';
    $message = ArtisanCommandLine::parse($line, ArtisanCommandLine::AgentAllowList);

    expect($message)->toBeString();

    Livewire::test(Artisan::class, ['app' => 'portal'])
        ->set('commandLine', $line)
        ->call('run')
        ->assertSet('error', $message)
        ->assertSet('selectedRunId', null);

    $console = $rows(AuditAction::ArtisanRun)->sole();

    expect($console->target)->toBe('migrate:fresh')
        ->and((string) json_encode($console->toArray()))->not->toContain('--force')
        ->and((string) json_encode($console->toArray()))->not->toContain('--seed')
        ->and($console->status)->toBe(AuditStatus::Refused->value)
        ->and($rows(AuditAction::AgentArtisanRun)->sole()->status)->toBe(AuditStatus::Refused->value)
        ->and(ArtisanRun::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('is refused without a step-up and sends nothing', function () use ($rows): void {
    Livewire::test(Artisan::class, ['app' => 'portal'])
        ->set('commandLine', 'about')
        ->call('run')
        ->assertSet('error', Artisan::StepUpMessage);

    $console = $rows(AuditAction::ArtisanRun)->sole();

    expect($this->sent)->toBe([])
        ->and($this->m->paths)->toBe([])
        ->and($console->status)->toBe(AuditStatus::Refused->value)
        ->and($console->target)->toBe('about')
        ->and($rows(AuditAction::AgentArtisanRun))->toHaveCount(0)
        ->and(ArtisanRun::query()->count())->toBe(0);
});

it('refuses an empty or too long line without a target or a request', function (string $line, string $message) use ($rows): void {
    $this->steppedUp($this->user);

    Livewire::test(Artisan::class, ['app' => 'portal'])
        ->set('commandLine', $line)
        ->call('run')
        ->assertSet('error', $message);

    $console = $rows(AuditAction::ArtisanRun)->sole();

    expect($this->sent)->toBe([])
        ->and($console->status)->toBe(AuditStatus::Refused->value)
        ->and($console->target)->toBeNull();
})->with([
    'empty' => ['   ', 'Type a command, e.g. migrate:status.'],
    'too long' => ['about '.str_repeat('x', ArtisanCommandLine::MaxLength), 'The command line is too long.'],
]);

it('does not offer cancel on a paired app', function (): void {
    $this->steppedUp($this->user);

    $page = Livewire::test(Artisan::class, ['app' => 'portal'])
        ->assertSee('Run on Portal')
        ->assertSee('ops.agent.artisan.allowed')
        ->set('commandLine', 'about')
        ->call('run')
        ->assertSeeHtml('wire:poll')
        ->assertDontSeeHtml('wire:click="cancel');

    $page->call('cancel', 1)->assertStatus(404);
});

it('keeps this console\'s own runs local and unchanged', function () use ($rows): void {
    $this->steppedUp($this->user);

    Livewire::test(Artisan::class)
        ->assertSet('app', 'self')
        ->set('commandLine', 'migrate:status')
        ->call('run')
        ->assertSet('error', null);

    $run = ArtisanRun::query()->sole();
    $entry = $rows(AuditAction::ArtisanRun)->sole();

    expect($this->sent)->toBe([])
        ->and($entry->details)->toBe(['run' => $run->id])
        ->and($entry->target)->toBe('migrate:status')
        ->and($entry->status)->toBe(AuditStatus::Pending->value);
    Queue::assertPushed(RunArtisanCommand::class, fn (RunArtisanCommand $job): bool => $job->runId === $run->id
        && $job->auditId === $entry->id
        && $job->allowList === ArtisanCommandLine::ConsoleAllowList);
});
