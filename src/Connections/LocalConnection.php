<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use Closure;
use JsonException;
use LaravelAwsOps\Agent\ActOutcome;
use LaravelAwsOps\Agent\ApmRequestRefused;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Agent\AppApm;
use LaravelAwsOps\Agent\AppReads;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Artisan\ArtisanCommandLine;
use LaravelAwsOps\Artisan\LocalArtisanRuns;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * This console's own app, read and acted on in-process through the same
 * code the agent endpoints run (AppReads, AppActs, AppApm), so its answers
 * match a remote app's. Data comes back as wire types, as json_decode would give.
 *
 * Acts pass no AgentCall: AppWrites has already checked the permission and
 * the step-up and written the console's audit row, so AppActs records no
 * second row. Artisan runs use the console allow-list and LocalArtisanRuns.
 */
final class LocalConnection implements AppConnection
{
    public function __construct(
        private readonly AppReads $reads,
        private readonly AppActs $acts,
        private readonly LocalArtisanRuns $runs,
        private readonly LogRedactor $redactor,
        private readonly AppApm $apm,
    ) {}

    public function key(): string
    {
        return OpsApp::SelfKey;
    }

    public function name(): string
    {
        $name = config('app.name');

        return is_string($name) && $name !== '' ? $name : 'This app';
    }

    public function isLocal(): bool
    {
        return true;
    }

    public function health(): ReadOutcome
    {
        return self::wire($this->reads->health());
    }

    public function queues(): ReadOutcome
    {
        return self::wire($this->reads->queues());
    }

    public function cache(): ReadOutcome
    {
        return self::wire($this->reads->cache());
    }

    public function database(): ReadOutcome
    {
        return self::wire($this->reads->database());
    }

    public function schedule(): ReadOutcome
    {
        return self::wire($this->reads->schedule());
    }

    public function horizon(): ReadOutcome
    {
        return self::wire($this->reads->horizon());
    }

    public function about(): ReadOutcome
    {
        return self::wire($this->reads->about());
    }

    public function artisanRun(string $id): ReadOutcome
    {
        $run = preg_match(AppActs::RunIdPattern, $id) === 1 ? $this->runs->find((int) $id) : null;

        if ($run === null) {
            return ReadOutcome::unavailable('No such run.');
        }

        return self::wire(ReadOutcome::ok(AppActs::runView($run, $this->redactor, app(SecretScrubber::class))));
    }

    public function apmContext(): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->context([]));
    }

    public function apmOverview(ApmQuery $query): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->overview($query->parameters()));
    }

    public function apmRoutes(ApmQuery $query): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->requests($query->parameters()));
    }

    public function apmRoute(string $hash, ApmQuery $query): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->route($hash, $query->parameters()));
    }

    public function apmTimeline(string $trace, string $environment): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->timeline($trace, ['environment' => $environment]));
    }

    public function apmIssues(ApmQuery $query, ?string $status): ReadOutcome
    {
        $status = $status === null ? [] : ['status' => $status];

        return $this->apmRead(fn (): ReadOutcome => $this->apm->issues($query->parameters() + $status));
    }

    public function apmIssue(int $id, ApmQuery $query): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->issue((string) $id, $query->parameters()));
    }

    public function apmBreakdown(string $type, ApmQuery $query): ReadOutcome
    {
        return $this->apmRead(fn (): ReadOutcome => $this->apm->breakdown($query->parameters() + ['type' => $type]));
    }

    public function retryFailedJob(string $id, OperatorAct $act): ActResult
    {
        return $this->answer($this->acts->retryFailedJob($id, null), self::retried($id, $this->name()));
    }

    public function forgetFailedJob(string $id, OperatorAct $act): ActResult
    {
        return $this->answer($this->acts->forgetFailedJob($id, null), self::forgotJob($id, $this->name()));
    }

    public function forgetCacheKey(string $key, OperatorAct $act): ActResult
    {
        return $this->answer($this->acts->forgetCacheKey($key, null), self::forgotKey($this->name()));
    }

    public function runArtisan(string $line, OperatorAct $act): ActResult
    {
        $command = mb_strlen($line) > ArtisanCommandLine::MaxLength
            ? 'The command line is too long.'
            : ArtisanCommandLine::parse($line, ArtisanCommandLine::ConsoleAllowList);

        if (is_string($command)) {
            return ActResult::refused($command);
        }

        $run = $this->runs->start($command, $act->operatorId, $act->operatorName, $act->auditEntryId);

        return ActResult::succeeded(
            "Queued {$command->display()} on {$this->name()}.",
            ['run' => $run->id, 'status' => 'queued'],
            settledLater: true,
        );
    }

    public function setIssueStatus(string $environment, int $id, string $status, OperatorAct $act): ActResult
    {
        return $this->answer(
            $this->acts->setIssueStatus((string) $id, $environment, $status, null, $act->operatorId ?? '', $act->operatorName),
            self::issueStatusChanged($this->name()),
        );
    }

    /** "Changed the issue's status on {name}." */
    public static function issueStatusChanged(string $name): string
    {
        return "Changed the issue's status on {$name}.";
    }

    /** "Retried failed job {id} on {name}." */
    public static function retried(string $id, string $name): string
    {
        return "Retried failed job {$id} on {$name}.";
    }

    /** "Forgot failed job {id} on {name}." */
    public static function forgotJob(string $id, string $name): string
    {
        return "Forgot failed job {$id} on {$name}.";
    }

    /** "Forgot the cache key on {name}." */
    public static function forgotKey(string $name): string
    {
        return "Forgot the cache key on {$name}.";
    }

    private function answer(ActOutcome $outcome, string $done): ActResult
    {
        return ActResult::fromAnswer($outcome->status, $outcome->body(), $this->name(), $done);
    }

    /**
     * An APM read as wire types; a refused parameter is unavailable with
     * the reader's fixed message, as the agent's 422 maps remotely.
     *
     * @param  Closure(): ReadOutcome  $read
     */
    private function apmRead(Closure $read): ReadOutcome
    {
        try {
            return self::wire($read());
        } catch (ApmRequestRefused $e) {
            return ReadOutcome::unavailable($e->getMessage());
        }
    }

    /** An ok outcome's data as wire types; other outcomes pass through. */
    private static function wire(ReadOutcome $outcome): ReadOutcome
    {
        if (! $outcome->isOk()) {
            return $outcome;
        }

        try {
            return ReadOutcome::ok(json_decode(json_encode($outcome->data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return ReadOutcome::unavailable('The read could not be encoded.');
        }
    }
}
