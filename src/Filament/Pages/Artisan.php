<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use LaravelAwsOps\Artisan\ArtisanCommandLine;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Artisan\LocalArtisanRuns;
use LaravelAwsOps\Artisan\RunArtisanCommand;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use Livewire\Attributes\Locked;

/**
 * Runs one allow-listed artisan command on a queue worker
 * (ArtisanCommandLine, RunArtisanCommand) and follows its output. Needs
 * View and Artisan; running and cancelling need a step-up from the last
 * five minutes. Every run, cancel and refusal is audited.
 *
 * On a paired app the command goes to its signed agent through AppWrites
 * (Artisan, a step-up, audited here with the command name only and on the
 * app); the app checks its own allow-list (ops.agent.artisan.allowed) and
 * the page follows the run through the connection. History and cancel
 * are this console's own runs only: the agent has no cancel.
 */
class Artisan extends OpsPage
{
    use ConfirmsStepUp;
    use ScopedToApp;

    public const string StepUpMessage = 'Confirm with your passkey or authenticator code first.';

    protected string $view = 'ops::pages.artisan';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-command-line';

    protected static ?string $title = 'Artisan';

    protected static ?string $slug = 'artisan';

    protected static ?int $navigationSort = 47;

    public string $commandLine = '';

    public ?string $error = null;

    public ?int $selectedRunId = null;

    /** This session's runs on the paired app, newest first (ids on the app). */
    public const int MaxRemoteRuns = 25;

    /** @var list<int> */
    #[Locked]
    public array $remoteRunIds = [];

    /** This request's read of the selected remote run (each render reads once). */
    protected ?ReadOutcome $remoteRunOutcome = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && ConsolePermission::Artisan->grantedTo();
    }

    public function run(): void
    {
        $this->error = null;
        abort_unless(static::canAccess(), 403);

        $connection = $this->connection();
        abort_if($connection === null, 404);

        if (! $connection->isLocal()) {
            $this->runRemote($connection);

            return;
        }

        $audit = app(AuditLog::class);
        $command = ArtisanCommandLine::parse($this->commandLine);

        // A refused line is not recorded: only why it was refused.
        if (is_string($command)) {
            $this->error = $command;
            $audit->record(AuditAction::ArtisanRun, details: ['reason' => mb_substr($command, 0, 255)], status: AuditStatus::Refused);

            return;
        }

        $target = mb_substr($command->display(), 0, 255);
        $operator = app(Operators::class)->current();
        $stepUp = app(StepUp::class);

        if (! $this->steppedUp($stepUp, $operator)) {
            $this->error = self::StepUpMessage;
            $audit->record(AuditAction::ArtisanRun, $target, ['reason' => 'step-up required'], AuditStatus::Refused);

            return;
        }

        // The run first, then its audit row naming it (the log is
        // append-only, so the row cannot learn the run id later), then
        // the job that settles that row.
        $run = ArtisanRun::query()->create([
            'user_id' => $operator === null ? null : (string) $operator->getAuthIdentifier(),
            'user_email' => app(Operators::class)->displayName($operator),
            'command_line' => $command->display(),
            'status' => ArtisanRunStatus::Queued,
        ]);

        $entry = $audit->record(AuditAction::ArtisanRun, $target, ['run' => $run->id], AuditStatus::Pending, stepUpMethod: $stepUp->method($operator));
        RunArtisanCommand::dispatch($run->id, $entry->id);

        $this->selectedRunId = $run->id;
        $this->commandLine = '';
    }

    public function cancel(int $runId): void
    {
        $this->error = null;
        abort_unless(static::canAccess(), 403);
        // The agent has no cancel: only this console's own runs.
        abort_unless($this->isLocalApp(), 404);

        $run = ArtisanRun::query()->find($runId);

        if ($run === null || $run->isFinished()) {
            return;
        }

        $audit = app(AuditLog::class);
        $operator = app(Operators::class)->current();
        $stepUp = app(StepUp::class);
        $target = mb_substr($run->command_line, 0, 255);

        if (! $this->steppedUp($stepUp, $operator)) {
            $this->error = self::StepUpMessage;
            $audit->record(AuditAction::ArtisanCancel, $target, ['run' => $run->id, 'reason' => 'step-up required'], AuditStatus::Refused);

            return;
        }

        $run->update(['cancel_requested' => true]);
        $audit->record(AuditAction::ArtisanCancel, $target, ['run' => $run->id], stepUpMethod: $stepUp->method($operator));
    }

    /**
     * A run on the paired app: checked here only for an empty or overlong
     * line, guarded by AppWrites, and audited with the command name only;
     * the app checks its allow-list and audits its side.
     */
    private function runRemote(AppConnection $connection): void
    {
        $line = trim($this->commandLine);

        if ($line === '' || mb_strlen($line) > ArtisanCommandLine::MaxLength) {
            $this->error = $line === '' ? 'Type a command, e.g. migrate:status.' : 'The command line is too long.';
            app(AuditLog::class)->record(AuditAction::ArtisanRun, null, ['app' => $connection->key(), 'reason' => $this->error], AuditStatus::Refused);

            return;
        }

        $result = app(AppWrites::class)->perform(
            $connection,
            AuditAction::ArtisanRun,
            ConsolePermission::Artisan,
            // Never the arguments: the console cannot check them.
            target: self::commandName($line),
            details: [],
            act: static fn (OperatorAct $act): ActResult => $connection->runArtisan($line, $act),
        );

        if (! $result->isSucceeded()) {
            $this->error = $result->isRefused() && $result->message === (new StepUpRequired)->getMessage()
                ? self::StepUpMessage
                : $result->message;

            return;
        }

        $id = $result->data['run'] ?? null;

        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            $id = (int) $id;
            $this->remoteRunIds = array_slice([$id, ...array_values(array_diff($this->remoteRunIds, [$id]))], 0, self::MaxRemoteRuns);
            $this->selectedRunId = $id;
            $this->remoteRunOutcome = null;
        }

        $this->commandLine = '';
    }

    /** The command name of a line (after an optional "php artisan"), or null when it is not one. */
    public static function commandName(string $line): ?string
    {
        $stripped = preg_replace('/^\s*(php\s+)?artisan(\s+|$)/', '', $line) ?? '';
        $first = preg_split('/\s+/', trim($stripped), 2, PREG_SPLIT_NO_EMPTY)[0] ?? '';

        return preg_match('/\A[a-z][a-z0-9:_-]{0,99}\z/i', $first) === 1 ? $first : null;
    }

    private function steppedUp(StepUp $stepUp, ?Authenticatable $operator): bool
    {
        try {
            $stepUp->ensure($operator);
        } catch (StepUpRequired) {
            return false;
        }

        return true;
    }

    public function select(int $runId): void
    {
        // On a paired app, only this session's runs there.
        if ($this->isLocalApp() || in_array($runId, $this->remoteRunIds, true)) {
            $this->selectedRunId = $runId;
            $this->remoteRunOutcome = null;
        }
    }

    /**
     * This console's 25 latest runs, newest first; none on a paired app.
     *
     * @return Collection<int, ArtisanRun>
     */
    public function runs(): Collection
    {
        return $this->isLocalApp()
            ? app(LocalArtisanRuns::class)->latest()
            : new Collection;
    }

    /** The selected run of this console's own; null on a paired app. */
    public function selectedRun(): ?ArtisanRun
    {
        return $this->selectedRunId === null || ! $this->isLocalApp()
            ? null
            : app(LocalArtisanRuns::class)->find($this->selectedRunId);
    }

    /** The selected run on the paired app, read through its connection (AppActs::runView shape). */
    public function remoteRun(): ?ReadOutcome
    {
        if ($this->selectedRunId === null || $this->isLocalApp()) {
            return null;
        }

        return $this->remoteRunOutcome ??= $this->connection()?->artisanRun((string) $this->selectedRunId);
    }

    /** Whether the selected remote run is still to finish (the page keeps polling). */
    public function remoteRunPending(): bool
    {
        $outcome = $this->remoteRun();

        if ($outcome === null) {
            return false;
        }

        // Not answering (timeout, breaker): try again on the next poll.
        if ($outcome->state !== ReadState::Ok) {
            return $outcome->state === ReadState::Unavailable;
        }

        $status = ArtisanRunStatus::tryFrom(is_string($outcome->data['status'] ?? null) ? $outcome->data['status'] : '');

        return $status === null || ! $status->isFinal();
    }

    public function isLocalApp(): bool
    {
        return $this->connection()?->isLocal() ?? false;
    }

    public function appName(): string
    {
        return $this->connection()?->name() ?? $this->app;
    }

    /**
     * @return list<string>
     */
    public function allowedCommands(): array
    {
        return array_values(array_diff(ArtisanCommandLine::allowed(), ArtisanCommandLine::Refused));
    }
}
