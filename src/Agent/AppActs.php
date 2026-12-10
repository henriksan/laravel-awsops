<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Artisan\ArtisanCommandLine;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Artisan\RunArtisanCommand;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use Throwable;

/**
 * The agent's acts: each performs exactly one bounded action. No outcome
 * echoes its input: not the cache key, not the command line or its
 * arguments, not a failed job's payload.
 *
 * With an AgentCall (a signed request) the act is audited on this app
 * (Pending before it acts, then settled) with the console key, the
 * operator, the scope, the step-up claim and the outcome, and it is refused
 * (403, audited Refused) when the console signed no step-up claim.
 *
 * Without one (null) the act runs in-process for this app's own console,
 * whose guard has already checked permission and step-up and written the
 * audit row: nothing is recorded here and no claim is required.
 *
 * The scrubber (built from the current config and environment) is resolved
 * per call, not injected.
 */
final class AppActs
{
    /** Keys the agent itself uses (nonces, schedule runs); never forgotten here. */
    public const string ReservedCachePrefix = 'ops-agent:';

    public const int MaxCacheKeyLength = 250;

    public const string FailedJobIdPattern = '/\A[A-Za-z0-9-]{1,64}\z/';

    public const string RunIdPattern = '/\A[0-9]{1,18}\z/';

    public const string StepUpRequired = 'This act needs a step-up on the console.';

    public const string NotAnIssueStatus = 'Not an issue status: use open, resolved or ignored.';

    /** The statuses an issue may be set to (IssuesRead::STATUSES), for callers kept off the reads. */
    public const array IssueStatuses = IssuesRead::STATUSES;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly LogRedactor $redactor,
    ) {}

    public function retryFailedJob(string $id, ?AgentCall $call): ActOutcome
    {
        $target = self::jobTarget($id);

        if (($refusal = $this->stepUpRefusal($call, AuditAction::AgentQueueRetry, Scope::ActQueues, $target)) !== null) {
            return $refusal;
        }

        if ($target === null) {
            return $this->refuseJobId($call, AuditAction::AgentQueueRetry);
        }

        $failer = app('queue.failer');
        $job = $failer->find($id);

        if ($job === null) {
            $this->record($call, AuditAction::AgentQueueRetry, Scope::ActQueues, $id, ['reason' => 'not found'], AuditStatus::Failed);

            return ActOutcome::refused('No failed job with that id.', 404);
        }

        $entry = $this->record($call, AuditAction::AgentQueueRetry, Scope::ActQueues, $id, ['job' => self::displayName($job)], AuditStatus::Pending);

        try {
            Artisan::call('queue:retry', ['id' => [$id]]);
            $retried = $failer->find($id) === null;
        } catch (Throwable) {
            $retried = false;
        }

        $this->settle($entry, $retried ? AuditStatus::Succeeded : AuditStatus::Failed);

        return $retried
            ? ActOutcome::ok(['retried' => $id])
            : ActOutcome::failed('The job could not be retried.');
    }

    public function forgetFailedJob(string $id, ?AgentCall $call): ActOutcome
    {
        $target = self::jobTarget($id);

        if (($refusal = $this->stepUpRefusal($call, AuditAction::AgentQueueForget, Scope::ActQueues, $target)) !== null) {
            return $refusal;
        }

        if ($target === null) {
            return $this->refuseJobId($call, AuditAction::AgentQueueForget);
        }

        $failer = app('queue.failer');
        $job = $failer->find($id);

        if ($job === null) {
            $this->record($call, AuditAction::AgentQueueForget, Scope::ActQueues, $id, ['reason' => 'not found'], AuditStatus::Failed);

            return ActOutcome::refused('No failed job with that id.', 404);
        }

        $entry = $this->record($call, AuditAction::AgentQueueForget, Scope::ActQueues, $id, ['job' => self::displayName($job)], AuditStatus::Pending);

        try {
            $forgotten = (bool) $failer->forget($id);
        } catch (Throwable) {
            $forgotten = false;
        }

        $this->settle($entry, $forgotten ? AuditStatus::Succeeded : AuditStatus::Failed);

        return $forgotten
            ? ActOutcome::ok(['forgotten' => $id])
            : ActOutcome::failed('The job could not be forgotten.');
    }

    public function forgetCacheKey(mixed $key, ?AgentCall $call): ActOutcome
    {
        $reason = self::cacheKeyProblem($key);

        if (($refusal = $this->stepUpRefusal($call, AuditAction::AgentCacheForget, Scope::ActCache, $reason === null ? $key : null)) !== null) {
            return $refusal;
        }

        if ($reason !== null) {
            $this->record($call, AuditAction::AgentCacheForget, Scope::ActCache, is_string($key) && $key !== '' ? $key : null, ['reason' => $reason], AuditStatus::Refused);

            return ActOutcome::refused('Not a key this agent forgets.', 422);
        }

        /** @var string $key */
        $store = Cache::store();

        try {
            // Read before the pending row: audit details never change later.
            $existed = $store->has($key);
        } catch (Throwable) {
            $existed = null;
        }

        $entry = $this->record($call, AuditAction::AgentCacheForget, Scope::ActCache, $key, ['existed' => $existed], AuditStatus::Pending);

        try {
            $store->forget($key);
        } catch (Throwable) {
            $this->settle($entry, AuditStatus::Failed);

            return ActOutcome::failed('The key could not be forgotten.');
        }

        $this->settle($entry, AuditStatus::Succeeded);

        return ActOutcome::ok(['forgotten' => true, 'existed' => $existed]);
    }

    public function runArtisan(mixed $line, AgentCall $call): ActOutcome
    {
        if (($refusal = $this->stepUpRefusal($call, AuditAction::AgentArtisanRun, Scope::ActArtisan, null)) !== null) {
            return $refusal;
        }

        $parsed = match (true) {
            ! is_string($line) => 'Type a command, e.g. migrate:status.',
            mb_strlen($line) > ArtisanCommandLine::MaxLength => 'The command line is too long.',
            default => ArtisanCommandLine::parse($line, ArtisanCommandLine::AgentAllowList),
        };

        if (is_string($parsed)) {
            $this->record($call, AuditAction::AgentArtisanRun, Scope::ActArtisan, null, ['reason' => mb_substr($parsed, 0, 255)], AuditStatus::Refused);

            return ActOutcome::refused($parsed, 422);
        }

        $operator = mb_substr($call->operator ?? '', 0, 255);

        $run = ArtisanRun::query()->create([
            'user_id' => self::runOwner($call),
            'user_email' => $operator === '' ? null : $operator,
            'command_line' => $parsed->display(),
            'status' => ArtisanRunStatus::Queued,
        ]);

        $entry = $this->record($call, AuditAction::AgentArtisanRun, Scope::ActArtisan, $parsed->display(), ['run' => $run->id], AuditStatus::Pending);

        RunArtisanCommand::dispatch($run->id, $entry?->id, ArtisanCommandLine::AgentAllowList);

        return ActOutcome::ok(['run' => $run->id, 'status' => ArtisanRunStatus::Queued->value], 202);
    }

    /**
     * Resolve, ignore or reopen one of this app's NightOwl issues through
     * IssueStatus (ops.apm.write_connection). Signed, the console key is
     * NightOwl's activity user ("agent:{key id}") and the operator its name;
     * in-process, the console's operator is. The answer holds only
     * allow-listed values: the previous status and the new one.
     */
    public function setIssueStatus(string $id, mixed $environment, mixed $status, ?AgentCall $call, string $actorId = '', ?string $actorName = null): ActOutcome
    {
        $validId = preg_match(AppApm::IssueIdPattern, $id) === 1;
        $validEnvironment = is_string($environment) && in_array($environment, ApmScope::environments(), true);
        $target = $validId && $validEnvironment ? "{$environment}#{$id}" : null;

        if (($refusal = $this->stepUpRefusal($call, AuditAction::AgentApmIssueStatus, Scope::ActApm, $target)) !== null) {
            return $refusal;
        }

        $refused = match (true) {
            ! $validId => ['not an issue id', 'Not an issue id.', 422],
            ! $validEnvironment => ['not an environment', 'Not an APM environment of this app.', 422],
            ! is_string($status) || ! in_array($status, IssuesRead::STATUSES, true) => ['not a status', self::NotAnIssueStatus, 422],
            IssueStatus::connectionName() === null => ['not configured', IssueStatus::NotConfigured, 409],
            default => null,
        };

        if ($refused !== null) {
            [$reason, $message, $code] = $refused;
            $this->record($call, AuditAction::AgentApmIssueStatus, Scope::ActApm, $target, ['reason' => $reason], AuditStatus::Refused);

            return ActOutcome::refused($message, $code);
        }

        /** @var string $environment */
        /** @var string $status */
        if ($call !== null) {
            $userId = self::runOwner($call);
            $operator = $call->operator ?? '';
            $userName = $operator !== '' ? $operator : 'console '.substr($call->console->keyId, 0, 8);
            $meta = ['console_key' => $call->console->keyId];
        } else {
            $userId = $actorId;
            $userName = $actorName;
            $meta = [];
        }

        $entry = $this->record($call, AuditAction::AgentApmIssueStatus, Scope::ActApm, $target, ['to' => $status], AuditStatus::Pending);

        try {
            $previous = app(IssueStatus::class)->changeBy($environment, (int) $id, $status, $userId, $userName, $meta);
        } catch (Throwable $e) {
            report($e);
            $this->settle($entry, AuditStatus::Failed);

            return ActOutcome::failed('The status could not be changed: the NightOwl database refused the write.');
        }

        if ($previous === null) {
            $this->settle($entry, AuditStatus::Failed);

            return ActOutcome::failed('This issue no longer exists.', 404);
        }

        $this->settle($entry, AuditStatus::Succeeded);

        return ActOutcome::ok([
            'previous' => in_array($previous, IssuesRead::STATUSES, true) ? $previous : null,
            'status' => $status,
        ]);
    }

    /** A run this console key started; a read, so it needs no step-up claim. */
    public function showArtisanRun(string $run, AgentCall $call): ActOutcome
    {
        $found = preg_match(self::RunIdPattern, $run) === 1
            ? ArtisanRun::query()
                ->whereKey((int) $run)
                ->where('user_id', self::runOwner($call))
                ->first()
            : null;

        if ($found === null) {
            return ActOutcome::refused('No such run for this console key.', 404);
        }

        return ActOutcome::ok(self::runView($found, $this->redactor, app(SecretScrubber::class)));
    }

    /**
     * A run as the agent shows it: the command name only (never its
     * arguments) and the output scrubbed of configured secrets and redacted.
     *
     * @return array{id: int, command: string, status: string, exit_code: ?int, output: string, started_at: ?string, finished_at: ?string}
     */
    public static function runView(ArtisanRun $run, LogRedactor $redactor, SecretScrubber $scrubber): array
    {
        return [
            'id' => $run->id,
            'command' => explode(' ', $run->command_line, 2)[0],
            'status' => $run->status->value,
            'exit_code' => $run->exit_code,
            'output' => $redactor->redact($scrubber->scrubText($run->output ?? '')),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /** Why this is not a key the agent forgets; null when it is. */
    public static function cacheKeyProblem(mixed $key): ?string
    {
        return match (true) {
            ! is_string($key) => 'not a string',
            $key === '' => 'empty',
            mb_strlen($key) > self::MaxCacheKeyLength => 'too long',
            preg_match('/[\x00-\x1F\x7F]/', $key) === 1 => 'control characters',
            str_starts_with($key, self::ReservedCachePrefix) => 'reserved',
            default => null,
        };
    }

    /**
     * A signed act without the console's step-up claim: audited Refused and
     * refused before anything is looked up. Null when the act may go on.
     */
    private function stepUpRefusal(?AgentCall $call, AuditAction $action, Scope $scope, ?string $target): ?ActOutcome
    {
        if ($call === null || $call->stepUp !== null) {
            return null;
        }

        $this->record($call, $action, $scope, $target, ['reason' => 'step-up required'], AuditStatus::Refused);

        return ActOutcome::refused(self::StepUpRequired, 403);
    }

    private function refuseJobId(?AgentCall $call, AuditAction $action): ActOutcome
    {
        $this->record($call, $action, Scope::ActQueues, null, ['reason' => 'not a job id'], AuditStatus::Refused);

        return ActOutcome::refused('Not a failed job id.', 422);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(?AgentCall $call, AuditAction $action, Scope $scope, ?string $target, array $details, AuditStatus $status): ?AuditEntry
    {
        if ($call === null) {
            return null;
        }

        return $this->audit->recordAgentCall($action, $call->console->keyId, $call->operator, $scope->value, $target, $details, $status, $call->stepUp?->method, $call->stepUp?->at);
    }

    private function settle(?AuditEntry $entry, AuditStatus $status): void
    {
        if ($entry !== null) {
            $this->audit->settle($entry, $status);
        }
    }

    private static function jobTarget(string $id): ?string
    {
        return preg_match(self::FailedJobIdPattern, $id) === 1 ? $id : null;
    }

    private static function runOwner(AgentCall $call): string
    {
        return 'agent:'.substr($call->console->keyId, 0, 32);
    }

    private static function displayName(object $job): ?string
    {
        $payload = json_decode((string) ($job->payload ?? ''), true);
        $name = is_array($payload) ? ($payload['displayName'] ?? null) : null;

        return is_string($name) ? mb_substr($name, 0, 255) : null;
    }
}
