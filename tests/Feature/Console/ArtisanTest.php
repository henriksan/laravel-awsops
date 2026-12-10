<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use LaravelAwsOps\Artisan\ArtisanCommandLine;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Artisan\RunArtisanCommand;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Artisan;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->artisanOperator = ['infra_ops.view', 'infra_ops.artisan'];
});

$audits = static fn (AuditAction $action, AuditStatus $status) => AuditEntry::query()->where('action', $action->value)->where('status', $status->value);

$queuedRun = static fn (string $line): ArtisanRun => ArtisanRun::query()->create(['command_line' => $line, 'status' => ArtisanRunStatus::Queued]);

describe('access', function (): void {
    it('is hidden from an operator without the artisan ability', function (): void {
        $this->actingAsVerifiedOperator(['infra_ops.view']);

        expect(Artisan::canAccess())->toBeFalse();
        $this->get('/ops/self/artisan')->assertForbidden();
        $this->get('/ops/audit')->assertOk()->assertDontSee(url('/ops/self/artisan'));
    });

    it('opens for an operator with view and artisan', function (): void {
        $this->actingAsVerifiedOperator($this->artisanOperator);

        expect(Artisan::canAccess())->toBeTrue();
        $this->get('/ops/self/artisan')->assertOk()
            ->assertSee('Run a command')
            ->assertSee('Running a command needs a step-up')
            ->assertSee('about, migrate:status, queue:failed, schedule:list');
        $this->get('/ops/audit')->assertOk()->assertSee(url('/ops/self/artisan'));
    });

    it('needs view as well as artisan', function (): void {
        $this->actingAsVerifiedOperator(['infra_ops.artisan']);

        expect(Artisan::canAccess())->toBeFalse();
        $this->get('/ops/self/artisan')->assertForbidden();
    });

    it('sits after Queues in the menu', function (): void {
        expect(ConsolePanelProvider::Pages)->toContain(Artisan::class)
            ->and(array_search(Artisan::class, ConsolePanelProvider::Pages, true))
            ->toBe(array_search(Queues::class, ConsolePanelProvider::Pages, true) + 1);
    });
});

describe('running', function () use ($audits): void {
    it('queues an allowed command once stepped up, and audits it', function () use ($audits): void {
        Queue::fake();
        $operator = $this->actingAsVerifiedOperator($this->artisanOperator);
        app(StepUp::class)->record($operator);
        Filament::setCurrentPanel('ops');

        Livewire::test(Artisan::class)
            ->set('commandLine', 'php artisan migrate:status --pending')
            ->call('run')
            ->assertSet('error', null)
            ->assertSet('commandLine', '');

        $run = ArtisanRun::query()->sole();
        $entry = $audits(AuditAction::ArtisanRun, AuditStatus::Pending)->sole();

        expect($run->command_line)->toBe('migrate:status --pending')
            ->and($run->status)->toBe(ArtisanRunStatus::Queued)
            ->and($run->user_id)->toBe((string) $operator->getKey())
            ->and(DB::table('ops_artisan_runs')->count())->toBe(1)
            ->and($entry->target)->toBe('migrate:status --pending')
            ->and($entry->step_up_method)->toBe(StepUp::MethodTotp)
            ->and($entry->details)->toBe(['run' => $run->id]);
        Queue::assertPushed(RunArtisanCommand::class, 1);
        Queue::assertPushed(RunArtisanCommand::class, fn (RunArtisanCommand $job): bool => $job->runId === $run->id && $job->auditId === $entry->id);
    });

    it('asks for a step-up first', function () use ($audits): void {
        Queue::fake();
        $this->actingAsVerifiedOperator($this->artisanOperator);
        Filament::setCurrentPanel('ops');

        Livewire::test(Artisan::class)->set('commandLine', 'migrate:status')->call('run')
            ->assertSet('error', Artisan::StepUpMessage);

        Queue::assertNothingPushed();
        expect(ArtisanRun::query()->count())->toBe(0)
            ->and($audits(AuditAction::ArtisanRun, AuditStatus::Refused)->sole()->target)->toBe('migrate:status');
    });

    it('refuses dangerous, unknown and malformed commands, and audits the refusal', function (string $line, string $message) use ($audits): void {
        Queue::fake();
        Process::fake();
        app(StepUp::class)->record($this->actingAsVerifiedOperator($this->artisanOperator));
        Filament::setCurrentPanel('ops');

        Livewire::test(Artisan::class)->set('commandLine', $line)->call('run')
            ->assertSet('error', fn (?string $error): bool => str_contains((string) $error, $message));

        Queue::assertNothingPushed();
        Process::assertNothingRan();
        $entry = $audits(AuditAction::ArtisanRun, AuditStatus::Refused)->sole();
        expect(ArtisanRun::query()->count())->toBe(0)
            ->and($entry->target)->toBeNull()
            ->and($entry->details['reason'])->toContain($message);
    })->with([
        'wipe' => ['db:wipe', 'Refused'],
        'fresh' => ['migrate:fresh', 'Refused'],
        'tinker' => ['tinker', 'Refused'],
        'down' => ['php artisan down', 'Refused'],
        'unknown' => ['no-such:command', 'Not allowed'],
        'shell' => ['about; rm -rf /', 'Not an artisan command name'],
        'upper case' => ['ABOUT', 'Not an artisan command name'],
        'empty' => ['   ', 'Type a command'],
    ]);

    it('refuses an allow-listed command this app does not register', function (): void {
        config(['ops.console.artisan.allowed' => ['about', 'no-such:command']]);

        expect(ArtisanCommandLine::parse('no-such:command'))->toBe('No such command: no-such:command');
    });

    it('refuses a command outside the allow-list even if registered', function () use ($audits): void {
        Queue::fake();
        app(StepUp::class)->record($this->actingAsVerifiedOperator($this->artisanOperator));
        Filament::setCurrentPanel('ops');

        Livewire::test(Artisan::class)->set('commandLine', 'route:list')->call('run')
            ->assertSet('error', 'Not allowed: route:list is not on ops.console.artisan.allowed.');

        Queue::assertNothingPushed();
        expect($audits(AuditAction::ArtisanRun, AuditStatus::Refused)->count())->toBe(1);
    });

    it('refuses a refused command even when allow-listed', function (): void {
        config(['ops.console.artisan.allowed' => ['db:wipe', 'about']]);

        expect(ArtisanCommandLine::parse('db:wipe'))->toBeString()->toStartWith('Refused')
            ->and(ArtisanCommandLine::parse('about'))->toBeInstanceOf(ArtisanCommandLine::class);
    });
});

describe('the job', function () use ($audits, $queuedRun): void {
    it('runs the command as separate arguments, never through a shell, and keeps its output', function () use ($audits, $queuedRun): void {
        Process::fake(['*' => Process::result("Laravel Version\nDone", exitCode: 0)]);
        $run = $queuedRun('about');
        $entry = app(AuditLog::class)->record(AuditAction::ArtisanRun, 'about', ['run' => $run->id], AuditStatus::Pending);

        (new RunArtisanCommand($run->id, $entry->id))->handle();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'artisan', 'about', '--no-interaction']
            && $process->path === base_path());
        expect($run->fresh())
            ->status->toBe(ArtisanRunStatus::Succeeded)
            ->exit_code->toBe(0)
            ->output->toContain('Done')
            ->and($entry->fresh()->status)->toBe('succeeded')
            ->and($entry->fresh()->finished_at)->not->toBeNull()
            ->and($audits(AuditAction::ArtisanRun, AuditStatus::Succeeded)->count())->toBe(1);
    });

    it('never runs a stored command that is no longer allowed', function () use ($audits, $queuedRun): void {
        Process::fake();
        $wipe = $queuedRun('db:wipe');

        (new RunArtisanCommand($wipe->id))->handle();

        Process::assertNothingRan();
        expect($wipe->fresh()->status)->toBe(ArtisanRunStatus::Failed)
            ->and($wipe->fresh()->output)->toContain('Refused')
            ->and($audits(AuditAction::ArtisanRun, AuditStatus::Failed)->count())->toBe(1);

        // Allowed when queued, taken off the allow-list before it ran.
        $about = $queuedRun('about');
        $entry = app(AuditLog::class)->record(AuditAction::ArtisanRun, 'about', ['run' => $about->id], AuditStatus::Pending);
        config(['ops.console.artisan.allowed' => ['migrate:status']]);

        (new RunArtisanCommand($about->id, $entry->id))->handle();

        Process::assertNothingRan();
        expect($about->fresh()->status)->toBe(ArtisanRunStatus::Failed)
            ->and($entry->fresh()->status)->toBe('failed');
    });

    it('records a failing command', function () use ($queuedRun): void {
        Process::fake(['*' => Process::result('', 'Something broke', exitCode: 1)]);
        $run = $queuedRun('migrate:status');

        (new RunArtisanCommand($run->id))->handle();

        expect($run->fresh())->status->toBe(ArtisanRunStatus::Failed)->exit_code->toBe(1)->output->toContain('Something broke');
    });

    it('does not start a run cancelled while queued, nor run one twice', function () use ($queuedRun): void {
        Process::fake();
        $cancelled = $queuedRun('about');
        $cancelled->update(['cancel_requested' => true]);
        $done = ArtisanRun::query()->create(['command_line' => 'about', 'status' => ArtisanRunStatus::Succeeded]);

        (new RunArtisanCommand($cancelled->id))->handle();
        (new RunArtisanCommand($done->id))->handle();

        Process::assertNothingRan();
        expect($cancelled->fresh()->status)->toBe(ArtisanRunStatus::Cancelled)
            ->and($done->fresh()->status)->toBe(ArtisanRunStatus::Succeeded);
    });

    it('stays inside the queue timeouts', function (): void {
        $job = new RunArtisanCommand(1);

        expect($job->tries)->toBe(1)
            ->and($job->timeout)->toBe(300)
            ->and(RunArtisanCommand::MaxSeconds)->toBe(270)->toBeLessThan($job->timeout)
            ->and(ArtisanCommandLine::Refused)->toContain('tinker', 'db:wipe', 'migrate:fresh');
    });
});

describe('cancelling', function () use ($audits, $queuedRun): void {
    it('cancels only after a step-up, audited', function () use ($audits, $queuedRun): void {
        $operator = $this->actingAsVerifiedOperator($this->artisanOperator);
        $run = $queuedRun('about');
        Filament::setCurrentPanel('ops');

        Livewire::test(Artisan::class)->call('cancel', $run->id)->assertSet('error', Artisan::StepUpMessage);

        expect($run->fresh()->cancel_requested)->toBeFalse()
            ->and($audits(AuditAction::ArtisanCancel, AuditStatus::Refused)->sole()->target)->toBe('about');

        app(StepUp::class)->record($operator);
        Livewire::test(Artisan::class)->call('cancel', $run->id)->assertSet('error', null);

        $entry = $audits(AuditAction::ArtisanCancel, AuditStatus::Ok)->sole();
        expect($run->fresh()->cancel_requested)->toBeTrue()
            ->and($entry->details)->toBe(['run' => $run->id])
            ->and($entry->step_up_method)->toBe(StepUp::MethodTotp);
    });

    it('refuses run and cancel to an operator without the artisan ability', function () use ($queuedRun): void {
        $operator = $this->actingAsVerifiedOperator(['infra_ops.view']);
        app(StepUp::class)->record($operator);
        $run = $queuedRun('about');
        Filament::setCurrentPanel('ops');

        expect(fn () => (new Artisan)->cancel($run->id))->toThrow(HttpException::class)
            ->and(fn () => (new Artisan)->run())->toThrow(HttpException::class)
            ->and($run->fresh()->cancel_requested)->toBeFalse();
    });
});
