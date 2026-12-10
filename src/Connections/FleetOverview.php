<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Alarms\Alarm;
use LaravelAwsOps\Alarms\CloudWatchAlarms;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Apm\OverviewRead;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Fleet\AppRegistry;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Fleet\FleetClient;
use LaravelAwsOps\Fleet\PreparedFleetCall;
use LaravelAwsOps\Fleet\RegistryAwsMapping;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * The Fleet page's data: one row per app.
 *
 * selfEntry() and remoteRows() call nothing: they are the placeholders the
 * page renders first. loadRemote() reads every paired app's health,
 * queues and about in one Http::pool, each call one attempt bounded by
 * ops.fleet.timeout (connect and total), so the remote rows take at most
 * one timeout; it never reads this console itself. localRow() reads this
 * console in-process, in its own (isolated) Livewire request, and starts
 * no read once ops.fleet.timeout has passed; a read already in flight
 * cannot be interrupted, so its worst case is one timeout plus that read.
 * Concurrency of the two needs a host with more than one worker (PHP-FPM,
 * Octane); a single-worker server runs them one after the other.
 *
 * openAlarms() counts alarms in ALARM from each app's AWS mapping, through
 * the cached CloudWatch read, as a later step.
 */
final class FleetOverview
{
    /** @var list<string> the agent reads of a remote row */
    public const array RemoteReads = ['health', 'queues', 'about'];

    /** @var array<string, string> local step => how a skipped step is named */
    private const array StepWords = ['queues' => 'queues', 'about' => 'last deploy', 'error rate' => 'error rate'];

    public function __construct(
        private readonly AppRegistry $registry,
        private readonly AppConnections $connections,
        private readonly CircuitBreaker $breaker,
        private readonly AgentClient $client,
        private readonly CurrentApp $currentApp,
        private readonly Container $container,
    ) {}

    /** This console's row, still loading. Calls nothing. */
    public function selfEntry(): FleetRow
    {
        $self = $this->registry->selfEntry();

        return new FleetRow(OpsApp::SelfKey, (string) $self->name, (string) $self->environment, 'local');
    }

    /**
     * Every paired app's row, still loading, by key. Calls nothing.
     *
     * @return list<FleetRow>
     */
    public function remoteRows(): array
    {
        return array_map(self::identity(...), $this->apps());
    }

    /**
     * Every paired app read in one parallel round: health, queues and
     * about, each one attempt within ops.fleet.timeout and no retry. An
     * untrusted app, one without the read scope and one whose breaker is
     * open are not called. Never reads this console.
     *
     * @return list<FleetRow>
     */
    public function loadRemote(): array
    {
        /** @var array<string, FleetRow> $rows */
        $rows = [];
        /** @var array<string, RemoteConnection> $connections */
        $connections = [];
        /** @var array<string, array<string, PreparedFleetCall|ReadOutcome>> $pending */
        $pending = [];

        foreach ($this->apps() as $app) {
            $row = self::identity($app);
            $key = $app->key;

            if ($app->status !== AppStatus::Trusted) {
                $rows[$key] = $row->with(['reach' => 'untrusted', 'note' => 'Calls stopped: it answered with another key.']);

                continue;
            }

            if (! in_array(Scope::Read, $app->grantedScopes(), true)) {
                $rows[$key] = $row->with(['reach' => 'refused', 'note' => 'no read scope']);

                continue;
            }

            $retryIn = $this->breaker->retryIn($key);

            if ($retryIn !== null && $retryIn > 0) {
                $rows[$key] = $row->with(['reach' => 'not_answering', 'note' => "retry in {$retryIn} s"]);

                continue;
            }

            $connection = $this->connections->for($key);

            if (! $connection instanceof RemoteConnection) {
                $rows[$key] = $row->with(['reach' => 'refused', 'note' => 'not a paired app']);

                continue;
            }

            $rows[$key] = $row;
            $connections[$key] = $connection;

            foreach (self::RemoteReads as $read) {
                $pending[$key][$read] = $connection->pendingRead($read);
            }
        }

        $results = $this->send($connections, $pending);

        foreach ($pending as $key => $reads) {
            $rows[$key] = $this->settle($rows[$key], $connections[$key], $reads, $results);
        }

        return array_values($rows);
    }

    /**
     * This console's row, read in-process: health, then queues, then
     * about, then the APM error rate (when ops.apm.connection is set). No
     * read starts once ops.fleet.timeout has passed: the row is then slow
     * and names what it did not read. A read in flight is not interrupted;
     * each catches its own failure.
     */
    public function localRow(): FleetRow
    {
        $budget = CircuitBreaker::timeout();
        $start = hrtime(true);
        $local = $this->connections->local();

        $steps = ['queues', 'about'];

        if (NightOwlDatabase::isConfigured()) {
            $steps[] = 'error rate';
        }

        $values = [];
        $health = $local->health();
        $values += self::healthValues($health);
        $notes = $health->isOk() ? [] : [self::message($health, 'health')];
        $skipped = [];

        foreach ($steps as $step) {
            if ($skipped !== [] || (hrtime(true) - $start) / 1e9 >= $budget) {
                $skipped[] = self::StepWords[$step];

                continue;
            }

            if ($step === 'queues') {
                $outcome = $local->queues();
                $values += self::queueValues($outcome);
            } elseif ($step === 'about') {
                $outcome = $local->about();
                $values += self::aboutValues($outcome);
            } else {
                $outcome = $this->errorRate();
                $values['errorRate'] = $outcome->isOk() && is_float($outcome->data) ? $outcome->data : null;
            }

            if (! $outcome->isOk()) {
                $notes[] = self::message($outcome, $step);
            }
        }

        $row = $this->selfEntry()->with($values);

        if ($skipped !== []) {
            $seconds = self::seconds($budget);

            return $row->with([
                'reach' => 'slow',
                'note' => "This console's own reads took longer than {$seconds} s; ".implode(', ', $skipped).' not read.',
            ]);
        }

        return $row->with([
            'reach' => self::degraded($values) ? 'degraded' : 'ok',
            'note' => $notes === [] ? null : implode(' ', $notes),
        ]);
    }

    /**
     * Open alarms per app key from its AWS mapping: this console through
     * CurrentApp (no app selected), a paired app through its registry
     * mapping. Uses the cached CloudWatch read.
     *
     * @param  list<string>  $keys
     * @return array<string, array{count: ?int, note: ?string}>
     */
    public function openAlarms(array $keys): array
    {
        $result = [];

        foreach ($keys as $key) {
            try {
                $aws = $this->awsApp($key);
            } catch (Throwable) {
                $aws = null;
            }

            if ($aws === null) {
                $result[$key] = ['count' => null, 'note' => 'no AWS mapping'];

                continue;
            }

            if ($aws->alarmPrefixes === []) {
                $result[$key] = ['count' => null, 'note' => 'no alarm prefixes'];

                continue;
            }

            try {
                $outcome = (new CloudWatchAlarms($this->container->make(AwsResolver::class)->forAwsApp($aws)))->cachedAlarms();
            } catch (Throwable) {
                $outcome = ReadOutcome::unavailable('unavailable');
            }

            if (! $outcome->isOk() || ! is_array($outcome->data)) {
                $result[$key] = ['count' => null, 'note' => 'unavailable'];

                continue;
            }

            $count = 0;

            foreach ($outcome->data as $alarm) {
                if ($alarm instanceof Alarm && $alarm->isAlarming()) {
                    $count++;
                }
            }

            $result[$key] = ['count' => $count, 'note' => null];
        }

        return $result;
    }

    /**
     * The registry's paired apps by key (never a reserved key).
     *
     * @return list<OpsApp>
     */
    private function apps(): array
    {
        try {
            $apps = OpsApp::query()->orderBy('key')->get()->all();
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(
            $apps,
            static fn (OpsApp $app): bool => ! in_array($app->key, OpsApp::ReservedKeys, true),
        ));
    }

    private static function identity(OpsApp $app): FleetRow
    {
        return new FleetRow(
            (string) $app->key,
            (string) $app->name,
            (string) $app->environment,
            $app->status === AppStatus::Trusted ? 'trusted' : 'untrusted',
        );
    }

    /**
     * Every prepared call in one Http::pool.
     *
     * @param  array<string, RemoteConnection>  $connections
     * @param  array<string, array<string, PreparedFleetCall|ReadOutcome>>  $pending
     * @return array<array-key, mixed> by "{key}|{read}"
     */
    private function send(array $connections, array $pending): array
    {
        $any = false;

        foreach ($pending as $reads) {
            foreach ($reads as $call) {
                $any = $any || $call instanceof PreparedFleetCall;
            }
        }

        if (! $any) {
            return [];
        }

        try {
            return Http::pool(static function (Pool $pool) use ($connections, $pending): void {
                foreach ($pending as $key => $reads) {
                    foreach ($reads as $read => $call) {
                        if ($call instanceof PreparedFleetCall) {
                            $connections[$key]->dispatch($pool->as("{$key}|{$read}"), $call);
                        }
                    }
                }
            });
        } catch (Throwable) {
            // Every entry is then missing: each counts as a connection failure.
            return [];
        }
    }

    /**
     * @param  array<string, PreparedFleetCall|ReadOutcome>  $reads
     * @param  array<array-key, mixed>  $results
     */
    private function settle(FleetRow $row, RemoteConnection $connection, array $reads, array $results): FleetRow
    {
        $key = $row->key;
        $sent = 0;
        $failed = 0;
        $untrusted = false;
        /** @var array<string, ReadOutcome> $outcomes */
        $outcomes = [];

        foreach ($reads as $read => $call) {
            if ($call instanceof ReadOutcome) {
                $outcomes[$read] = $call;

                continue;
            }

            $sent++;
            $result = $results["{$key}|{$read}"] ?? null;

            if (! $result instanceof Response && ! $result instanceof Throwable) {
                $result = new ConnectionException("No answer from {$key}.");
            }

            $outcome = $connection->settleRead($read, $call, $result);
            $outcomes[$read] = $outcome;
            $error = null;

            if ($result instanceof Response && ! $outcome->isOk()) {
                // Why the answer was not read: settleRead keeps it to itself.
                try {
                    $this->client->receive($call->request, $result);
                } catch (Throwable $e) {
                    $error = $e;
                }
            }

            if ($error instanceof UntrustedAgentResponse && in_array($error->reason, FleetClient::UntrustingReasons, true)) {
                $untrusted = true;
            }

            if ($connection->transportFailed($result, $error)) {
                $failed++;
            }
        }

        if ($sent > 0) {
            if ($failed > 0) {
                $this->breaker->recordFailure($key);
            } else {
                $this->breaker->recordSuccess($key);
            }
        }

        $values = [
            ...self::healthValues($outcomes['health']),
            ...self::queueValues($outcomes['queues']),
            ...self::aboutValues($outcomes['about']),
        ];

        $notes = [];

        foreach ($outcomes as $read => $outcome) {
            if (! $outcome->isOk()) {
                $notes[] = self::message($outcome, $read);
            }
        }

        $note = $notes === [] ? null : implode(' ', array_unique($notes));

        $reach = match (true) {
            $untrusted => 'untrusted_answer',
            $sent === 0 => 'refused',
            $failed === $sent => 'unreachable',
            self::degraded($values) => 'degraded',
            default => 'ok',
        };

        if ($reach === 'unreachable') {
            $note = 'Unreachable within '.self::seconds(CircuitBreaker::timeout()).' s';
        }

        return $row->with([...$values, 'reach' => $reach, 'note' => $note]);
    }

    /** server_errors / requests over the last hour, from the local NightOwl database. */
    private function errorRate(): ReadOutcome
    {
        try {
            $outcome = $this->container->make(OverviewRead::class)->read(ApmScope::fromInput(null, ApmRange::Hour->value));
        } catch (Throwable) {
            return ReadOutcome::unavailable('The error rate could not be read.');
        }

        if (! $outcome->isOk()) {
            return $outcome;
        }

        $totals = is_array($outcome->data) && is_array($outcome->data['totals'] ?? null) ? $outcome->data['totals'] : [];
        $requests = $totals['requests'] ?? null;
        $errors = $totals['server_errors'] ?? null;

        if (! is_int($requests) || ! is_int($errors) || $requests <= 0) {
            return ReadOutcome::ok(null);
        }

        return ReadOutcome::ok((float) $errors / $requests);
    }

    private function awsApp(string $key): ?AwsApp
    {
        if ($key === OpsApp::SelfKey) {
            return $this->currentApp->app();
        }

        $row = OpsApp::query()->where('key', $key)->first();

        if (! $row instanceof OpsApp || in_array($key, OpsApp::ReservedKeys, true)) {
            return null;
        }

        return RegistryAwsMapping::awsApp($row, $this->container->make(AwsApps::class));
    }

    /**
     * @return array{database?: ?string, cache?: ?string}
     */
    private static function healthValues(ReadOutcome $outcome): array
    {
        if (! $outcome->isOk() || ! is_array($outcome->data)) {
            return [];
        }

        $state = static fn (mixed $value): ?string => in_array($value, ['ok', 'unavailable'], true) ? $value : null;

        return [
            'database' => $state($outcome->data['database'] ?? null),
            'cache' => $state($outcome->data['cache'] ?? null),
        ];
    }

    /**
     * @return array{queueDepth?: ?int, failedJobs?: ?int}
     */
    private static function queueValues(ReadOutcome $outcome): array
    {
        if (! $outcome->isOk() || ! is_array($outcome->data)) {
            return [];
        }

        $depth = null;

        foreach (is_array($outcome->data['queues'] ?? null) ? $outcome->data['queues'] : [] as $queue) {
            $size = is_array($queue) ? ($queue['size'] ?? null) : null;

            if (is_int($size)) {
                $depth = ($depth ?? 0) + $size;
            }
        }

        $failed = is_array($outcome->data['failed'] ?? null) ? ($outcome->data['failed']['count'] ?? null) : null;

        return ['queueDepth' => $depth, 'failedJobs' => is_int($failed) ? $failed : null];
    }

    /**
     * @return array{deployCommit?: ?string}
     */
    private static function aboutValues(ReadOutcome $outcome): array
    {
        if (! $outcome->isOk() || ! is_array($outcome->data)) {
            return [];
        }

        $commit = $outcome->data['deploy_commit'] ?? null;

        return ['deployCommit' => is_string($commit) && preg_match('/\A[0-9a-f]{7,40}\z/i', $commit) === 1 ? strtolower(substr($commit, 0, 12)) : null];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function degraded(array $values): bool
    {
        return ($values['database'] ?? null) === 'unavailable' || ($values['cache'] ?? null) === 'unavailable';
    }

    private static function message(ReadOutcome $outcome, string $read): string
    {
        return is_string($outcome->message) && $outcome->message !== '' ? $outcome->message : "The {$read} could not be read.";
    }

    private static function seconds(float $seconds): string
    {
        return $seconds == (int) $seconds ? (string) (int) $seconds : (string) $seconds;
    }
}
