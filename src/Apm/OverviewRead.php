<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Illuminate\Database\ConnectionInterface;
use LaravelAwsOps\Support\ReadOutcome;
use stdClass;

/**
 * The Application overview: an environment's requests, exceptions, jobs and
 * slowest routes and queries over the scope.
 */
class OverviewRead
{
    public const TOP = 5;

    public function __construct(private readonly NightOwlDatabase $nightOwl) {}

    /**
     * @return ReadOutcome holding array{
     *                     totals: array{requests: int, client_errors: int, server_errors: int, avg_ms: ?float, p95_ms: ?float, exceptions: int, jobs_processed: int, jobs_failed: int, jobs_released: int},
     *                     requests: array<string, array{success_count: int, client_error_count: int, server_error_count: int, p95_ms: ?float, avg_ms: ?float}>,
     *                     exceptions: array<string, array{call_count: int}>,
     *                     jobs: array<string, array{processed_count: int, failed_count: int, released_count: int}>,
     *                     slowest_routes: list<array{route: string, calls: int, p95_ms: ?float}>,
     *                     slowest_queries: list<array{sql: string, calls: int, total_ms: ?float, p95_ms: ?float}>
     *                     }
     */
    public function read(ApmScope $scope): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($scope): array {
            $requests = Rollups::totals($db, $scope, 'request', ['call_count', 'client_error_count', 'server_error_count'], durations: true);
            $exceptions = Rollups::totals($db, $scope, 'exception', ['call_count']);
            $jobs = Rollups::totals($db, $scope, 'job', ['processed_count', 'failed_count', 'released_count']);

            return [
                'totals' => [
                    'requests' => $requests['call_count'],
                    'client_errors' => $requests['client_error_count'],
                    'server_errors' => $requests['server_error_count'],
                    'avg_ms' => $requests['avg_ms'],
                    'p95_ms' => $requests['p95_ms'],
                    'exceptions' => $exceptions['call_count'],
                    'jobs_processed' => $jobs['processed_count'],
                    'jobs_failed' => $jobs['failed_count'],
                    'jobs_released' => $jobs['released_count'],
                ],
                'requests' => $this->requestSeries($db, $scope),
                'exceptions' => Rollups::series($db, $scope, 'exception', ['call_count']),
                'jobs' => Rollups::series($db, $scope, 'job', ['processed_count', 'failed_count', 'released_count']),
                'slowest_routes' => $this->slowestRoutes($db, $scope),
                'slowest_queries' => $this->slowestQueries($db, $scope),
                'nodes' => $this->nodes($db, $scope),
            ];
        });
    }

    /**
     * Requests per bucket by status class, with each bucket's p95 and average.
     *
     * @return array<string, array{success_count: int, client_error_count: int, server_error_count: int, p95_ms: ?float, avg_ms: ?float}>
     */
    private function requestSeries(ConnectionInterface $db, ApmScope $scope): array
    {
        $series = Rollups::series($db, $scope, 'request', ['success_count', 'client_error_count', 'server_error_count', 'call_count', 'total_duration'], sketch: true);

        return array_map(function (array $bucket): array {
            $calls = (int) $bucket['call_count'];
            $avg = $calls > 0 ? Sketch::ms(((int) $bucket['total_duration']) / $calls) : null;
            unset($bucket['call_count'], $bucket['total_duration']);

            /** @var array{success_count: int, client_error_count: int, server_error_count: int, p95_ms: ?float} $bucket */
            return $bucket + ['avg_ms' => $avg];
        }, $series);
    }

    /**
     * @return list<array{route: string, calls: int, p95_ms: ?float}>
     */
    private function slowestRoutes(ConnectionInterface $db, ApmScope $scope): array
    {
        $rows = Rollups::rows($db->select(
            'SELECT MAX(route_methods) AS methods, MAX(route_path) AS path, SUM(call_count) AS calls,'
            .' nightowl_ddsketch_agg(sketch) AS sketch, MIN(min_duration) AS min_duration, MAX(max_duration) AS max_duration,'
            .' SUM(total_duration) AS total_duration'
            .' FROM '.$scope->table('request')
            .' WHERE environment = ? AND bucket_start >= ? AND bucket_start < ?'
            .' GROUP BY group_hash ORDER BY SUM(total_duration) DESC LIMIT 50',
            Rollups::where($scope),
        ));

        $routes = array_map(fn (stdClass $row): array => [
            'route' => trim(($row->methods ?? '').' '.($row->path ?? '')),
            'calls' => (int) $row->calls,
            'p95_ms' => Sketch::percentileMs($row->sketch, 0.95, $row->min_duration, $row->max_duration),
        ], $rows);

        usort($routes, fn (array $a, array $b): int => ($b['p95_ms'] ?? 0) <=> ($a['p95_ms'] ?? 0));

        return array_slice($routes, 0, self::TOP);
    }

    /**
     * @return list<array{sql: string, calls: int, total_ms: ?float, p95_ms: ?float}>
     */
    private function slowestQueries(ConnectionInterface $db, ApmScope $scope): array
    {
        $rows = Rollups::rows($db->select(
            'SELECT MAX(sql_query) AS sql, SUM(call_count) AS calls, SUM(total_duration) AS total_duration,'
            .' nightowl_ddsketch_agg(sketch) AS sketch, MIN(min_duration) AS min_duration, MAX(max_duration) AS max_duration'
            .' FROM '.$scope->table('query')
            .' WHERE environment = ? AND bucket_start >= ? AND bucket_start < ?'
            .' GROUP BY group_hash ORDER BY SUM(total_duration) DESC LIMIT '.self::TOP,
            Rollups::where($scope),
        ));

        return array_map(fn (stdClass $row): array => [
            'sql' => (string) $row->sql,
            'calls' => (int) $row->calls,
            'total_ms' => Sketch::ms($row->total_duration),
            'p95_ms' => Sketch::percentileMs($row->sketch, 0.95, $row->min_duration, $row->max_duration),
        ], $rows);
    }

    /**
     * Per node (the agent's server name, the task's host name): its single
     * requests over the scope, which NightOwl keeps 14 days, and its
     * exceptions from the per-server rollup.
     *
     * @return list<array{server: string, requests: int, server_errors: int, avg_ms: ?float, p95_ms: ?float, exceptions: int}>
     */
    private function nodes(ConnectionInterface $db, ApmScope $scope): array
    {
        [$environment, $from, $to] = Rollups::where($scope);

        $requests = Rollups::rows($db->select(
            'SELECT s.value AS server, COUNT(*) AS requests, COUNT(*) FILTER (WHERE r.status_code >= 500) AS server_errors,'
            .' AVG(r.duration) AS avg_duration, percentile_cont(0.95) WITHIN GROUP (ORDER BY r.duration) AS p95_duration'
            .' FROM nightowl_requests_v2 r JOIN nightowl_dict_string s ON s.id = r.server_id'
            ." WHERE r.environment_id = (SELECT id FROM nightowl_dict_string WHERE kind = 'environment' AND value = ?)"
            .' AND r.created_at >= ? AND r.created_at < ?'
            .' GROUP BY s.value ORDER BY s.value',
            [$environment, $from, $to],
        ));

        $exceptions = [];

        foreach (Rollups::rows($db->select(
            'SELECT server, SUM(call_count) AS calls FROM '.$scope->table('exception_server').' WHERE '.Rollups::whereSql().' GROUP BY server',
            Rollups::where($scope),
        )) as $row) {
            $exceptions[(string) $row->server] = (int) $row->calls;
        }

        $nodes = array_map(fn (stdClass $row): array => [
            'server' => (string) $row->server,
            'requests' => (int) $row->requests,
            'server_errors' => (int) $row->server_errors,
            'avg_ms' => Sketch::ms($row->avg_duration),
            'p95_ms' => Sketch::ms($row->p95_duration),
            'exceptions' => $exceptions[(string) $row->server] ?? 0,
        ], $requests);

        foreach (array_diff_key($exceptions, array_flip(array_column($nodes, 'server'))) as $server => $count) {
            $nodes[] = ['server' => (string) $server, 'requests' => 0, 'server_errors' => 0, 'avg_ms' => null, 'p95_ms' => null, 'exceptions' => $count];
        }

        return $nodes;
    }
}
