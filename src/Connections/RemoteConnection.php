<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Agent\AppApm;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Fleet\FleetCallRefused;
use LaravelAwsOps\Fleet\FleetClient;
use LaravelAwsOps\Fleet\PreparedFleetCall;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\AgentReply;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use RuntimeException;
use Throwable;

/**
 * A paired app, read and acted on over its signed agent API through
 * FleetClient (which guards trust) with ops.fleet.timeout as the connect
 * and total timeout of every call.
 *
 * Reads retry ops.fleet.read_retries times, re-signed each time, but only
 * on a connection failure or an unsigned answer with status >= 500; acts
 * never retry, since a lost answer does not mean the act did not happen.
 *
 * The app's circuit breaker counts connection failures and untrusted
 * answers that do not mark the app Untrusted, once per read or act; any
 * verified answer is a success. A refusal before sending, a wrong key or
 * a bad signature (which mark the app Untrusted) and a missing console
 * key are not counted. While the breaker is open nothing is sent; a
 * half-open probe makes a single attempt.
 *
 * APM reads use scope apm, carry their filters in the signed query and
 * never touch a database here: the app reads its own NightOwl. The agent's
 * 422 refusal of a filter maps to unavailable with its message, as
 * LocalConnection answers it; a missing route, issue or timeline is null.
 */
final class RemoteConnection implements AppConnection
{
    /** @var array<string, string> read => agent path */
    public const array Reads = [
        'health' => 'v1/health',
        'queues' => 'v1/queues',
        'cache' => 'v1/cache',
        'database' => 'v1/database',
        'schedule' => 'v1/schedule',
        'horizon' => 'v1/horizon',
        'about' => 'v1/app',
    ];

    /** Untrusted answers the breaker counts: the app stays Trusted after them. */
    private const array CountedReasons = [
        UntrustedAgentResponse::Unsigned,
        UntrustedAgentResponse::MalformedSignature,
        UntrustedAgentResponse::Stale,
        UntrustedAgentResponse::DigestMismatch,
        UntrustedAgentResponse::UnexpectedAnswer,
    ];

    public function __construct(
        private readonly OpsApp $app,
        private readonly FleetClient $fleet,
        private readonly AgentClient $client,
        private readonly CircuitBreaker $breaker,
    ) {}

    public function key(): string
    {
        return $this->app->key;
    }

    public function name(): string
    {
        return $this->app->name;
    }

    public function isLocal(): bool
    {
        return false;
    }

    public function health(): ReadOutcome
    {
        return $this->read('health');
    }

    public function queues(): ReadOutcome
    {
        return $this->read('queues');
    }

    public function cache(): ReadOutcome
    {
        return $this->read('cache');
    }

    public function database(): ReadOutcome
    {
        return $this->read('database');
    }

    public function schedule(): ReadOutcome
    {
        return $this->read('schedule');
    }

    public function horizon(): ReadOutcome
    {
        return $this->read('horizon');
    }

    public function about(): ReadOutcome
    {
        return $this->read('about');
    }

    public function artisanRun(string $id): ReadOutcome
    {
        if (preg_match(AppActs::RunIdPattern, $id) !== 1) {
            return ReadOutcome::unavailable('No such run.');
        }

        return $this->read('artisan run', Scope::ActArtisan, "v1/artisan/{$id}");
    }

    /**
     * issue_status holds only when the agent offers it and this console's
     * registry grants act:apm, so the buttons hide when the act would be
     * refused before sending.
     */
    public function apmContext(): ReadOutcome
    {
        $outcome = $this->read('APM context', Scope::Apm, 'v1/apm/context');

        if (! $outcome->isOk() || ! is_array($outcome->data)) {
            return $outcome;
        }

        $data = $outcome->data;
        $data['issue_status'] = ($data['issue_status'] ?? null) === true
            && in_array(Scope::ActApm, $this->app->grantedScopes(), true);

        return ReadOutcome::ok($data);
    }

    public function apmOverview(ApmQuery $query): ReadOutcome
    {
        return $this->read('APM overview', Scope::Apm, 'v1/apm/overview', $query->parameters());
    }

    public function apmRoutes(ApmQuery $query): ReadOutcome
    {
        return $this->read('APM requests', Scope::Apm, 'v1/apm/requests', $query->parameters());
    }

    public function apmRoute(string $hash, ApmQuery $query): ReadOutcome
    {
        if (preg_match(AppApm::RouteHashPattern, $hash) !== 1) {
            return ReadOutcome::ok(null);
        }

        return self::nullable($this->read('APM route', Scope::Apm, "v1/apm/routes/{$hash}", $query->parameters()));
    }

    public function apmTimeline(string $trace, string $environment): ReadOutcome
    {
        if (! Str::isUuid($trace)) {
            return ReadOutcome::ok(null);
        }

        return self::nullable($this->read('APM timeline', Scope::Apm, 'v1/apm/timeline/'.$trace, ['environment' => $environment]));
    }

    public function apmIssues(ApmQuery $query, ?string $status): ReadOutcome
    {
        $status = $status === null ? [] : ['status' => $status];

        return $this->read('APM issues', Scope::Apm, 'v1/apm/issues', $query->parameters() + $status);
    }

    public function apmIssue(int $id, ApmQuery $query): ReadOutcome
    {
        if ($id < 0 || preg_match(AppApm::IssueIdPattern, (string) $id) !== 1) {
            return ReadOutcome::ok(null);
        }

        return self::nullable($this->read('APM issue', Scope::Apm, "v1/apm/issues/{$id}", $query->parameters()));
    }

    public function apmBreakdown(string $type, ApmQuery $query): ReadOutcome
    {
        return $this->read('APM breakdown', Scope::Apm, 'v1/apm/breakdown', $query->parameters() + ['type' => $type]);
    }

    public function retryFailedJob(string $id, OperatorAct $act): ActResult
    {
        if (preg_match(AppActs::FailedJobIdPattern, $id) !== 1) {
            return ActResult::refused('Not a failed job id.');
        }

        return $this->act(Scope::ActQueues, "v1/queues/failed/{$id}/retry", null, $act, LocalConnection::retried($id, $this->name()));
    }

    public function forgetFailedJob(string $id, OperatorAct $act): ActResult
    {
        if (preg_match(AppActs::FailedJobIdPattern, $id) !== 1) {
            return ActResult::refused('Not a failed job id.');
        }

        return $this->act(Scope::ActQueues, "v1/queues/failed/{$id}/forget", null, $act, LocalConnection::forgotJob($id, $this->name()));
    }

    public function forgetCacheKey(string $key, OperatorAct $act): ActResult
    {
        if (AppActs::cacheKeyProblem($key) !== null) {
            return ActResult::refused('Not a key this agent forgets.');
        }

        return $this->act(Scope::ActCache, 'v1/cache/forget', ['key' => $key], $act, LocalConnection::forgotKey($this->name()));
    }

    public function runArtisan(string $line, OperatorAct $act): ActResult
    {
        return $this->act(Scope::ActArtisan, 'v1/artisan', ['command' => $line], $act, "Queued on {$this->name()}.");
    }

    public function setIssueStatus(string $environment, int $id, string $status, OperatorAct $act): ActResult
    {
        if ($id < 0) {
            return ActResult::refused('Not an issue id.');
        }

        if (! in_array($status, AppActs::IssueStatuses, true)) {
            return ActResult::refused(AppActs::NotAnIssueStatus);
        }

        return $this->act(
            Scope::ActApm,
            "v1/apm/issues/{$id}/status",
            ['environment' => $environment, 'status' => $status],
            $act,
            LocalConnection::issueStatusChanged($this->name()),
        );
    }

    /**
     * One read prepared for a pooled send (the Fleet page): a signed call,
     * or the outcome when nothing may be sent (breaker open, refused).
     */
    public function pendingRead(string $read): PreparedFleetCall|ReadOutcome
    {
        $path = self::Reads[$read] ?? null;

        if ($path === null) {
            return ReadOutcome::unavailable("Unknown read: {$read}.");
        }

        if (! $this->breaker->allows($this->app->key)) {
            return $this->notAnswering();
        }

        try {
            return $this->fleet->prepare($this->app, Scope::Read, 'GET', $path);
        } catch (Throwable $e) {
            return $this->readFailure($e);
        }
    }

    /**
     * Send a prepared read with ops.fleet.timeout, e.g. into an Http::pool
     * entry. One attempt, no retry.
     */
    public function dispatch(PendingRequest $request, PreparedFleetCall $call): Response|PromiseInterface
    {
        return $this->client->dispatch($request, $call->request, CircuitBreaker::timeout());
    }

    /**
     * A pooled read's outcome from what dispatching it gave: the same
     * mapping as read(), with no breaker accounting and no retry.
     */
    public function settleRead(string $read, PreparedFleetCall $call, Response|Throwable $result): ReadOutcome
    {
        return $this->settle($call, $result)[0];
    }

    /**
     * Whether a call failed at transport level, as the breaker counts it:
     * a connection failure, or an untrusted answer that leaves the app
     * Trusted.
     *
     * @param  Throwable|null  $settleError  what completing $result threw, if anything
     */
    public function transportFailed(Response|Throwable $result, ?Throwable $settleError): bool
    {
        return self::counts($result instanceof Throwable ? $result : $settleError);
    }

    /**
     * @param  array<string, string>  $query  sent in the signed query string
     */
    private function read(string $read, Scope $scope = Scope::Read, ?string $path = null, array $query = []): ReadOutcome
    {
        $path ??= self::Reads[$read];
        $key = $this->app->key;
        $probe = $this->breaker->retryIn($key) !== null;

        if (! $this->breaker->allows($key)) {
            return $this->notAnswering();
        }

        $attempts = $probe ? 1 : 1 + CircuitBreaker::readRetries();
        $attempt = 0;
        $error = null;

        do {
            $attempt++;

            try {
                $call = $this->fleet->prepare($this->app, $scope, 'GET', $path, $query);
            } catch (Throwable $e) {
                // Nothing was sent this time: only an earlier attempt counts.
                if ($attempt > 1) {
                    $this->account($error);
                }

                return $this->readFailure($e);
            }

            try {
                $result = $this->client->dispatch(Http::createPendingRequest(), $call->request, CircuitBreaker::timeout());
            } catch (Throwable $e) {
                $result = $e;
            }

            if ($result instanceof PromiseInterface) {
                $result = new RuntimeException('A synchronous agent request returned a promise.');
            }

            [$outcome, $error] = $this->settle($call, $result);
        } while ($attempt < $attempts && self::retries($error));

        $this->account($error);

        return $outcome;
    }

    /**
     * @param  array<array-key, mixed>|null  $json
     */
    private function act(Scope $scope, string $path, ?array $json, OperatorAct $act, string $done): ActResult
    {
        if (! $this->breaker->allows($this->app->key)) {
            return ActResult::failed($this->notAnsweringMessage());
        }

        try {
            $reply = $this->fleet->send(
                $this->app,
                $scope,
                'POST',
                $path,
                json: $json ?? [],
                operator: $act->operatorName,
                stepUp: $act->stepUpHeader(),
                timeout: CircuitBreaker::timeout(),
            );
        } catch (FleetCallRefused $e) {
            return ActResult::refused($e->getMessage());
        } catch (ConnectionException $e) {
            $this->account($e);

            return ActResult::failed("No answer from {$this->name()} within {$this->seconds()} s: the act may still have happened; check {$this->name()}'s audit log.");
        } catch (UntrustedAgentResponse $e) {
            $this->account($e);

            return ActResult::failed("{$this->name()}'s answer could not be trusted ({$e->reason}).");
        } catch (RuntimeException $e) {
            return ActResult::failed($e->getMessage());
        }

        $this->account(null);

        return ActResult::fromAnswer($reply->status, $reply->body, $this->name(), $done);
    }

    /**
     * Complete a dispatched call and map it.
     *
     * @return array{0: ReadOutcome, 1: Throwable|null}
     */
    private function settle(PreparedFleetCall $call, Response|Throwable $result): array
    {
        try {
            return [$this->answer($this->fleet->complete($call, $result)), null];
        } catch (Throwable $e) {
            return [$this->readFailure($e), $e];
        }
    }

    private function answer(AgentReply $reply): ReadOutcome
    {
        $message = is_string($reply->body['message'] ?? null) ? $reply->body['message'] : '';

        return match (true) {
            $reply->state() === 'ok' => ReadOutcome::ok($reply->body['data'] ?? null),
            $reply->state() === 'not_permitted' => ReadOutcome::restored(ReadState::NotPermitted, null, $message),
            $reply->state() === 'unavailable' => ReadOutcome::unavailable($message),
            $reply->state() === 'refused' && $reply->status === 422 => ReadOutcome::unavailable(mb_substr($message, 0, 255)),
            $reply->status === 403 => ReadOutcome::unavailable("{$this->name()} does not let this console read this (its ops.agent.scopes)."),
            default => ReadOutcome::unavailable("{$this->name()} answered with status {$reply->status}."),
        };
    }

    /** The agent's {value: null} (nothing found) as null. */
    private static function nullable(ReadOutcome $outcome): ReadOutcome
    {
        return $outcome->isOk() && $outcome->data === ['value' => null] ? ReadOutcome::ok(null) : $outcome;
    }

    private function readFailure(Throwable $e): ReadOutcome
    {
        return match (true) {
            $e instanceof FleetCallRefused => ReadOutcome::unavailable($e->getMessage()),
            $e instanceof UntrustedAgentResponse => ReadOutcome::unavailable("{$this->name()}'s answer could not be trusted ({$e->reason})."),
            $e instanceof ConnectionException => ReadOutcome::unavailable("Could not reach {$this->name()} within {$this->seconds()} s."),
            $e instanceof RuntimeException => ReadOutcome::unavailable($e->getMessage()),
            default => ReadOutcome::unavailable("The read from {$this->name()} failed."),
        };
    }

    /** Record the breaker once for a read or act that was sent; $error null is a verified answer. */
    private function account(?Throwable $error): void
    {
        if ($error === null) {
            $this->breaker->recordSuccess($this->app->key);
        } elseif (self::counts($error)) {
            $this->breaker->recordFailure($this->app->key);
        }
    }

    private static function counts(?Throwable $error): bool
    {
        return $error instanceof ConnectionException
            || ($error instanceof UntrustedAgentResponse && in_array($error->reason, self::CountedReasons, true));
    }

    private static function retries(?Throwable $error): bool
    {
        return $error instanceof ConnectionException
            || ($error instanceof UntrustedAgentResponse && $error->reason === UntrustedAgentResponse::Unsigned && $error->status >= 500);
    }

    private function notAnswering(): ReadOutcome
    {
        return ReadOutcome::unavailable($this->notAnsweringMessage());
    }

    private function notAnsweringMessage(): string
    {
        $seconds = $this->breaker->retryIn($this->app->key) ?? CircuitBreaker::cooldown();

        return "{$this->name()} is not answering; the console tries again in {$seconds} s.";
    }

    private function seconds(): string
    {
        $timeout = CircuitBreaker::timeout();

        return $timeout == (int) $timeout ? (string) (int) $timeout : (string) $timeout;
    }
}
