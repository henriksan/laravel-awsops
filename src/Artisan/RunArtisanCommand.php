<?php

declare(strict_types=1);

namespace LaravelAwsOps\Artisan;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Process;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use Throwable;

/**
 * Runs an ArtisanRun's command in its own PHP process on a queue worker,
 * saving its output every second so the page can follow it, then settles
 * the run's pending audit row.
 *
 * The stored command line is parsed again first: a command refused, or
 * taken off its allow-list (ops.console.artisan.allowed, or
 * ops.agent.artisan.allowed for an agent run) since it was queued, fails
 * without starting a process. The process gets its arguments as an array, never a
 * shell string.
 *
 * Once only: a retry would run the command twice. The process gets
 * MaxSeconds, under the job's $timeout (300 s), which must itself stay
 * under the host queue connection's retry_after so no second worker ever
 * picks the job up.
 */
class RunArtisanCommand implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const int MaxSeconds = 270;

    /** Output kept per run: the last part of a longer one. */
    public const int MaxOutputBytes = 512 * 1024;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * The allow-list the run is checked against. Declared with a default,
     * not promoted: a job serialized before this property existed comes
     * back with the default (a console run) instead of an uninitialized
     * property.
     */
    public string $allowList = ArtisanCommandLine::ConsoleAllowList;

    /**
     * @param  int|null  $auditId  the pending artisan.run (or agent.artisan) audit row to settle
     */
    public function __construct(public int $runId, public ?int $auditId = null, string $allowList = ArtisanCommandLine::ConsoleAllowList)
    {
        $this->allowList = $allowList;
    }

    public function handle(): void
    {
        $run = ArtisanRun::query()->find($this->runId);

        if ($run === null || $run->status !== ArtisanRunStatus::Queued) {
            return;
        }
        if ($run->cancel_requested) {
            $run->update(['status' => ArtisanRunStatus::Cancelled, 'finished_at' => now()]);
            $this->settle($run);

            return;
        }

        $command = in_array($this->allowList, ArtisanCommandLine::AllowLists, true)
            ? ArtisanCommandLine::parse($run->command_line, $this->allowList)
            : 'unknown allow-list.';

        if (is_string($command)) {
            $run->update(['status' => ArtisanRunStatus::Failed, 'output' => 'Not run: '.$command, 'finished_at' => now()]);
            $this->settle($run);

            return;
        }

        $run->update(['status' => ArtisanRunStatus::Running, 'started_at' => now()]);
        $output = '';

        try {
            $process = Process::path(base_path())
                ->timeout(self::MaxSeconds)
                ->start($command->argv());

            while ($process->running()) {
                $output = self::keep($output.$process->latestOutput().$process->latestErrorOutput());
                $run->update(['output' => $output]);

                if ($run->fresh()?->cancel_requested) {
                    $process->stop();
                    $run->update(['status' => ArtisanRunStatus::Cancelled, 'output' => $output, 'finished_at' => now()]);
                    $this->settle($run);

                    return;
                }

                $process->ensureNotTimedOut();
                sleep(1);
            }

            $result = $process->wait();
            $output = self::keep($output.$process->latestOutput().$process->latestErrorOutput());

            $run->update([
                'status' => $result->successful() ? ArtisanRunStatus::Succeeded : ArtisanRunStatus::Failed,
                'exit_code' => $result->exitCode(),
                'output' => $output,
                'finished_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $timedOut = $exception instanceof ProcessTimedOutException;

            $run->update([
                'status' => $timedOut ? ArtisanRunStatus::TimedOut : ArtisanRunStatus::Failed,
                'output' => self::keep($output."\n".($timedOut ? 'Stopped after '.self::MaxSeconds.' s.' : $exception->getMessage())),
                'finished_at' => now(),
            ]);
        }

        $this->settle($run);
    }

    /**
     * Settles the run's pending audit row: succeeded, or failed for any
     * other end. Without one (a run queued some other way), records one.
     */
    private function settle(ArtisanRun $run): void
    {
        $status = $run->status === ArtisanRunStatus::Succeeded ? AuditStatus::Succeeded : AuditStatus::Failed;
        $audit = app(AuditLog::class);
        $entry = $this->auditId === null ? null : AuditEntry::query()->find($this->auditId);

        if ($entry !== null
            && in_array($entry->action, [AuditAction::ArtisanRun->value, AuditAction::AgentArtisanRun->value], true)
            && $entry->status === AuditStatus::Pending->value) {
            $audit->settle($entry, $status);

            return;
        }

        $action = $this->allowList === ArtisanCommandLine::AgentAllowList ? AuditAction::AgentArtisanRun : AuditAction::ArtisanRun;

        $audit->record($action, mb_substr($run->command_line, 0, 255), ['run' => $run->id, 'end' => $run->status->value], $status);
    }

    private static function keep(string $output): string
    {
        return strlen($output) <= self::MaxOutputBytes
            ? $output
            : "[… earlier output dropped]\n".substr($output, -self::MaxOutputBytes);
    }
}
