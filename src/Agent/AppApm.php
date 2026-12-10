<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Closure;
use Illuminate\Support\Str;
use JsonException;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\BreakdownRead;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Apm\OverviewRead;
use LaravelAwsOps\Apm\RequestsRead;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * This app's APM, as the agent answers it and as a console reads its own
 * app in-process: the NightOwl reads for this app's own environments, with
 * allow-listed parameters (ApmRequest; a refusal throws ApmRequestRefused
 * before anything is read), every string redacted and clipped
 * (ApmRedaction) and one answer capped at ops.apm.limits.response_bytes.
 * The data keeps the read classes' shapes; only string values change.
 */
final class AppApm
{
    public const string RouteHashPattern = '/\A[0-9a-f]{32}\z/';

    public const string IssueIdPattern = '/\A[0-9]{1,18}\z/';

    /** @var array<string, list<string>> the parameters each read takes */
    public const array Parameters = [
        'context' => [],
        'overview' => ['environment', 'range'],
        'requests' => ['environment', 'range', 'limit'],
        'route' => ['environment', 'range'],
        'issues' => ['environment', 'range', 'status', 'limit'],
        'issue' => ['environment', 'range'],
        'timeline' => ['environment'],
        'breakdown' => ['environment', 'range', 'type', 'limit'],
    ];

    public const string ReadFailed = 'The APM data could not be read.';

    public const string EncodeFailed = 'The read could not be encoded.';

    public function __construct(private readonly ApmRedaction $redaction) {}

    /**
     * The environments this app offers and what it can do. issue_status is
     * whether a status change can be made: a write connection and, for a
     * signed call, the act:apm scope.
     *
     * @param  array<mixed>  $query
     * @return ReadOutcome holding array{environments: list<string>, configured: bool, issue_status: bool}
     */
    public function context(array $query, ?AgentCall $call = null): ReadOutcome
    {
        ApmRequest::parameters($query, self::Parameters['context']);

        return ReadOutcome::ok([
            'environments' => ApmScope::environments(),
            'configured' => NightOwlDatabase::isConfigured(),
            'issue_status' => IssueStatus::connectionName() !== null && ($call === null || $call->allows(Scope::ActApm)),
        ]);
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding OverviewRead's data
     */
    public function overview(array $query): ReadOutcome
    {
        $scope = ApmRequest::scope(ApmRequest::parameters($query, self::Parameters['overview']));

        return $this->finish(static fn (): ReadOutcome => app(OverviewRead::class)->read($scope));
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding RequestsRead::routes' data, at most limit rows
     */
    public function requests(array $query): ReadOutcome
    {
        $p = ApmRequest::parameters($query, self::Parameters['requests']);
        $scope = ApmRequest::scope($p);
        $limit = ApmRequest::limit($p, RequestsRead::ROUTES);

        return $this->finish(
            static fn (): ReadOutcome => app(RequestsRead::class)->routes($scope),
            static fn (array $rows): array => array_slice($rows, 0, $limit),
        );
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding RequestsRead::route's data, or null
     */
    public function route(string $hash, array $query): ReadOutcome
    {
        $scope = ApmRequest::scope(ApmRequest::parameters($query, self::Parameters['route']));

        if (preg_match(self::RouteHashPattern, $hash) !== 1) {
            return ReadOutcome::ok(null);
        }

        return $this->finish(static fn (): ReadOutcome => app(RequestsRead::class)->route($scope, $hash));
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding IssuesRead::issues' data, at most limit rows
     */
    public function issues(array $query): ReadOutcome
    {
        $p = ApmRequest::parameters($query, self::Parameters['issues']);
        $scope = ApmRequest::scope($p);
        $status = ApmRequest::status($p);
        $limit = ApmRequest::limit($p, IssuesRead::LIST);

        return $this->finish(
            static fn (): ReadOutcome => app(IssuesRead::class)->issues($scope, $status),
            static fn (array $rows): array => array_slice($rows, 0, $limit),
        );
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding IssuesRead::issue's data, or null
     */
    public function issue(string $id, array $query): ReadOutcome
    {
        $scope = ApmRequest::scope(ApmRequest::parameters($query, self::Parameters['issue']));

        if (preg_match(self::IssueIdPattern, $id) !== 1) {
            return ReadOutcome::ok(null);
        }

        return $this->finish(static fn (): ReadOutcome => app(IssuesRead::class)->issue($scope, (int) $id));
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding RequestsRead::timeline's data, or null
     */
    public function timeline(string $trace, array $query): ReadOutcome
    {
        $environment = ApmRequest::environment(ApmRequest::parameters($query, self::Parameters['timeline']));

        if (! Str::isUuid($trace)) {
            return ReadOutcome::ok(null);
        }

        return $this->finish(static fn (): ReadOutcome => app(RequestsRead::class)->timeline($environment, $trace), timeline: true);
    }

    /**
     * @param  array<mixed>  $query
     * @return ReadOutcome holding BreakdownRead's data, at most limit rows
     */
    public function breakdown(array $query): ReadOutcome
    {
        $p = ApmRequest::parameters($query, self::Parameters['breakdown']);
        $scope = ApmRequest::scope($p);
        $breakdown = ApmRequest::breakdown($p);
        $limit = ApmRequest::limit($p, BreakdownRead::GROUPS);

        return $this->finish(
            static fn (): ReadOutcome => app(BreakdownRead::class)->read($scope, $breakdown),
            static function (array $data) use ($limit): array {
                if (is_array($data['rows'] ?? null)) {
                    $data['rows'] = array_slice($data['rows'], 0, $limit);
                }

                return $data;
            },
        );
    }

    /**
     * Runs a read (parameters are already checked), then slices, redacts
     * and caps its data.
     *
     * @param  Closure(): ReadOutcome  $read
     * @param  (Closure(array<array-key, mixed>): array<array-key, mixed>)|null  $slice
     */
    private function finish(Closure $read, ?Closure $slice = null, bool $timeline = false): ReadOutcome
    {
        try {
            $outcome = $read();
        } catch (Throwable) {
            return ReadOutcome::unavailable(self::ReadFailed);
        }

        if (! $outcome->isOk() || $outcome->data === null) {
            return $outcome;
        }

        if (! is_array($outcome->data)) {
            return ReadOutcome::unavailable(self::ReadFailed);
        }

        $data = $this->redaction->apply($slice !== null ? $slice($outcome->data) : $outcome->data);

        try {
            if ($this->redaction->encodedSize($data) <= $this->redaction->responseBytes) {
                return ReadOutcome::ok($data);
            }

            $cut = $timeline && is_array($data['events'] ?? null) ? $this->cutTimeline($data) : null;

            return $cut !== null ? ReadOutcome::ok($cut) : ReadOutcome::unavailable($this->redaction->tooLarge());
        } catch (JsonException) {
            return ReadOutcome::unavailable(self::EncodeFailed);
        }
    }

    /**
     * A timeline under the cap: its request and the earliest events that
     * fit, marked truncated; null when the request alone is over the cap.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>|null
     *
     * @throws JsonException
     */
    private function cutTimeline(array $data): ?array
    {
        /** @var array<array-key, mixed> $events */
        $events = $data['events'];
        $data['events'] = [];
        $data['truncated'] = true;
        $size = $this->redaction->encodedSize($data);

        if ($size > $this->redaction->responseBytes) {
            return null;
        }

        $kept = [];

        foreach ($events as $event) {
            $eventSize = $this->redaction->encodedSize(is_array($event) ? $event : [$event]) + 1;

            if ($size + $eventSize > $this->redaction->responseBytes) {
                break;
            }

            $size += $eventSize;
            $kept[] = $event;
        }

        $data['events'] = $kept;

        return $data;
    }
}
