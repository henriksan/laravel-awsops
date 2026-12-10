<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use LaravelAwsOps\Support\ReadOutcome;
use stdClass;

/**
 * Requests: the routes table, one route's detail with its recent requests,
 * and one request's timeline. Routes come from the rollups; single requests
 * and their events from NightOwl's raw tables (14 days), whose labels sit in
 * dictionaries (nightowl_dict_string by kind, nightowl_dict_sql). Neither the
 * user (user_id) nor their IP address is read.
 */
class RequestsRead
{
    public const ROUTES = 200;

    public const RECENT = 50;

    /** Events of each kind on one timeline, at most. */
    public const EVENTS = 500;

    public function __construct(private readonly NightOwlDatabase $nightOwl) {}

    /**
     * @return ReadOutcome holding list<array{hash: string, route: string, calls: int, success: int, client_errors: int, server_errors: int, avg_ms: ?float, p95_ms: ?float, total_ms: ?float}>
     */
    public function routes(ApmScope $scope): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($scope): array {
            $rows = Rollups::rows($db->select(
                'SELECT group_hash AS hash, MAX(route_methods) AS methods, MAX(route_path) AS path,'
                .' SUM(call_count) AS calls, SUM(success_count) AS success, SUM(client_error_count) AS client_errors, SUM(server_error_count) AS server_errors,'
                .' SUM(total_duration) AS total_duration, nightowl_ddsketch_agg(sketch) AS sketch, MIN(min_duration) AS min_duration, MAX(max_duration) AS max_duration'
                .' FROM '.$scope->table('request')
                .' WHERE '.Rollups::whereSql()
                .' GROUP BY group_hash ORDER BY SUM(call_count) DESC LIMIT '.self::ROUTES,
                Rollups::where($scope),
            ));

            return array_map(fn (stdClass $row): array => [
                'hash' => (string) $row->hash,
                'route' => self::routeName($row->methods, $row->path),
                'calls' => (int) $row->calls,
                'success' => (int) $row->success,
                'client_errors' => (int) $row->client_errors,
                'server_errors' => (int) $row->server_errors,
                'avg_ms' => Rollups::durations($row, (int) $row->calls)['avg_ms'],
                'p95_ms' => Sketch::percentileMs($row->sketch, 0.95, $row->min_duration, $row->max_duration),
                'total_ms' => Sketch::ms($row->total_duration),
            ], $rows);
        });
    }

    /**
     * One route over the scope: its figures, a chart series and its most
     * recent requests. Null data when the route has no rows in the scope.
     *
     * @return ReadOutcome holding array{
     *                     route: string,
     *                     totals: array<string, float|int|null>,
     *                     series: array<string, array<string, float|int|null>>,
     *                     recent: list<array{at: string, trace: ?string, method: string, url: string, status: int, duration_ms: ?float, server: ?string, queries: int, exceptions: int}>
     *                     }|null
     */
    public function route(ApmScope $scope, string $hash): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($scope, $hash): ?array {
            $filters = ['group_hash' => $hash];
            $totals = Rollups::totals($db, $scope, 'request', ['call_count', 'success_count', 'client_error_count', 'server_error_count'], durations: true, filters: $filters);

            if ($totals['call_count'] === 0) {
                return null;
            }

            $name = Rollups::row($db->selectOne(
                'SELECT MAX(route_methods) AS methods, MAX(route_path) AS path FROM '.$scope->table('request').' WHERE '.Rollups::whereSql($filters),
                [...Rollups::where($scope), $hash],
            ));

            return [
                'route' => self::routeName($name?->methods, $name?->path),
                'totals' => $totals,
                'series' => Rollups::series($db, $scope, 'request', ['success_count', 'client_error_count', 'server_error_count'], sketch: true, filters: $filters),
                'recent' => $this->recent($db, $scope, $hash),
            ];
        });
    }

    /**
     * One request and everything its execution recorded, in order: queries,
     * cache events, outgoing requests, log lines and exceptions. Null data
     * when NightOwl has no request with this trace for the environment.
     *
     * @return ReadOutcome holding array{
     *                     request: array{at: string, method: string, url: string, route: string, status: int, duration_ms: ?float, server: ?string, memory_mb: ?float, phases: array<string, ?float>},
     *                     events: list<array{offset_ms: float, type: string, label: string, detail: ?string, duration_ms: ?float, level: ?string}>,
     *                     truncated: bool
     *                     }|null
     */
    public function timeline(string $environment, string $trace): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($environment, $trace): ?array {
            $request = Rollups::row($db->selectOne(
                'SELECT r.created_at, r.ts_us, r.url, r.status_code, r.duration, r.peak_memory_usage,'
                .' r.bootstrap, r.before_middleware, r.action, r.render, r.after_middleware, r.sending, r.terminating,'
                .' m.value AS method, s.value AS server, d.methods AS route_methods, d.path AS route_path'
                .' FROM nightowl_requests_v2 r'
                .' LEFT JOIN nightowl_dict_string m ON m.id = r.method_id'
                .' LEFT JOIN nightowl_dict_string s ON s.id = r.server_id'
                .' LEFT JOIN nightowl_dict_route d ON d.id = r.route_id'
                .' WHERE r.trace_id = ?::uuid AND r.environment_id = '.self::environmentId()
                .' ORDER BY r.ts_us LIMIT 1',
                [$trace, $environment],
            ));

            if ($request === null) {
                return null;
            }

            $start = (int) $request->ts_us;
            $window = self::window((string) $request->created_at);
            $events = [];
            $truncated = false;

            foreach ($this->eventQueries() as $type => $sql) {
                $rows = Rollups::rows($db->select($sql, [$trace, ...$window]));
                $truncated = $truncated || count($rows) > self::EVENTS;

                foreach (array_slice($rows, 0, self::EVENTS) as $row) {
                    $events[] = [
                        'offset_ms' => round(((int) $row->ts_us - $start) / 1_000, 2),
                        'type' => $type,
                        'label' => (string) $row->label,
                        'detail' => $row->detail === null ? null : (string) $row->detail,
                        'duration_ms' => Sketch::ms($row->duration),
                        'level' => $row->level ?? null,
                    ];
                }
            }

            usort($events, fn (array $a, array $b): int => $a['offset_ms'] <=> $b['offset_ms']);

            return [
                'request' => [
                    'at' => (string) $request->created_at,
                    'method' => (string) $request->method,
                    'url' => (string) $request->url,
                    'route' => self::routeName($request->route_methods, $request->route_path),
                    'status' => (int) $request->status_code,
                    'duration_ms' => Sketch::ms($request->duration),
                    'server' => $request->server,
                    'memory_mb' => $request->peak_memory_usage === null ? null : round(((int) $request->peak_memory_usage) / 1_048_576, 1),
                    'phases' => [
                        'Bootstrap' => Sketch::ms($request->bootstrap),
                        'Middleware' => Sketch::ms($request->before_middleware),
                        'Action' => Sketch::ms($request->action),
                        'Render' => Sketch::ms($request->render),
                        'After middleware' => Sketch::ms($request->after_middleware),
                        'Sending' => Sketch::ms($request->sending),
                        'Terminating' => Sketch::ms($request->terminating),
                    ],
                ],
                'events' => $events,
                'truncated' => $truncated,
            ];
        });
    }

    /**
     * @return list<array{at: string, trace: ?string, method: string, url: string, status: int, duration_ms: ?float, server: ?string, queries: int, exceptions: int}>
     */
    private function recent(ConnectionInterface $db, ApmScope $scope, string $hash): array
    {
        $rows = Rollups::rows($db->select(
            'SELECT r.created_at, r.trace_id::text AS trace, r.url, r.status_code, r.duration, r.queries, r.exceptions,'
            .' m.value AS method, s.value AS server'
            .' FROM nightowl_requests_v2 r'
            .' LEFT JOIN nightowl_dict_string m ON m.id = r.method_id'
            .' LEFT JOIN nightowl_dict_string s ON s.id = r.server_id'
            .' WHERE r.group_hash = decode(?, \'hex\') AND r.environment_id = '.self::environmentId()
            .' AND r.created_at >= ? AND r.created_at < ?'
            .' ORDER BY r.created_at DESC LIMIT '.self::RECENT,
            [$hash, $scope->environment, $scope->from->format('Y-m-d H:i:s'), $scope->to->format('Y-m-d H:i:s')],
        ));

        return array_map(fn (stdClass $row): array => [
            'at' => (string) $row->created_at,
            'trace' => $row->trace,
            'method' => (string) $row->method,
            'url' => (string) $row->url,
            'status' => (int) $row->status_code,
            'duration_ms' => Sketch::ms($row->duration),
            'server' => $row->server,
            'queries' => (int) $row->queries,
            'exceptions' => (int) $row->exceptions,
        ], $rows);
    }

    /**
     * Per event type, the SQL that reads one execution's rows (binding the
     * trace and the created_at window), one more than EVENTS so a cut shows.
     *
     * @return array<string, string>
     */
    private function eventQueries(): array
    {
        $limit = ' ORDER BY v.ts_us LIMIT '.(self::EVENTS + 1);
        $own = ' WHERE v.execution_id = ?::uuid AND v.created_at >= ? AND v.created_at < ?';

        return [
            'query' => 'SELECT v.ts_us, v.duration, q.sql AS label, CASE WHEN q.file IS NULL THEN NULL ELSE q.file || \':\' || q.line END AS detail, NULL AS level'
                .' FROM nightowl_queries_v2 v LEFT JOIN nightowl_dict_sql q ON q.id = v.sql_id'.$own.$limit,
            'cache' => 'SELECT v.ts_us, v.duration, e.value || \' \' || v.key AS label, st.value AS detail, NULL AS level'
                .' FROM nightowl_cache_events_v2 v LEFT JOIN nightowl_dict_string e ON e.id = v.event_type_id LEFT JOIN nightowl_dict_string st ON st.id = v.store_id'.$own.$limit,
            'outgoing' => 'SELECT v.ts_us, v.duration, m.value || \' \' || v.url AS label, v.status_code::text AS detail, NULL AS level'
                .' FROM nightowl_outgoing_requests_v2 v LEFT JOIN nightowl_dict_string m ON m.id = v.method_id'.$own.$limit,
            'log' => 'SELECT v.ts_us, NULL::bigint AS duration, v.message AS label, NULL AS detail, l.value AS level'
                .' FROM nightowl_logs_v2 v LEFT JOIN nightowl_dict_string l ON l.id = v.level_id'.$own.$limit,
            'exception' => 'SELECT v.ts_us, NULL::bigint AS duration, v.class || \': \' || v.message AS label, v.file || \':\' || v.line AS detail, NULL AS level'
                .' FROM nightowl_exceptions_v2 v'.$own.$limit,
        ];
    }

    /** The environment's id in NightOwl's dictionary, as a subquery binding its name. */
    private static function environmentId(): string
    {
        return "(SELECT id FROM nightowl_dict_string WHERE kind = 'environment' AND value = ?)";
    }

    /**
     * The created_at window an execution's rows fall in, so Postgres reads
     * only the request's daily partitions: a minute before it was stored to
     * an hour after (rows drain in batches).
     *
     * @return array{0: string, 1: string}
     */
    private static function window(string $createdAt): array
    {
        $at = CarbonImmutable::parse($createdAt, 'UTC');

        return [$at->subMinute()->format('Y-m-d H:i:s'), $at->addHour()->format('Y-m-d H:i:s')];
    }

    private static function routeName(?string $methods, ?string $path): string
    {
        $route = trim(($methods ?? '').' '.($path ?? ''));

        return $route === '' ? '(no route)' : $route;
    }
}
