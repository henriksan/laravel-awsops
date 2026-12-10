<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Illuminate\Database\ConnectionInterface;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * One Breakdown over the scope: its chart series, its totals and its groups.
 */
class BreakdownRead
{
    public const GROUPS = 200;

    public function __construct(private readonly NightOwlDatabase $nightOwl) {}

    /**
     * @return ReadOutcome holding array{
     *                     series: array<string, array<string, int>>,
     *                     totals: array<string, float|int|null>,
     *                     rows: list<array{name: string, detail: ?string, sums: array<string, int>, calls: int, avg_ms: ?float, p95_ms: ?float, total_ms: ?float}>
     *                     }
     */
    public function read(ApmScope $scope, Breakdown $breakdown): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($scope, $breakdown): array {
            $sums = array_keys($breakdown->sums);
            $totalColumns = array_values(array_unique(['call_count', ...$sums]));

            return [
                'series' => Rollups::series($db, $scope, $breakdown->type, array_keys($breakdown->chart)),
                'totals' => Rollups::totals($db, $scope, $breakdown->type, $totalColumns, durations: $breakdown->durations && $breakdown->sketch),
                'rows' => $this->rows($db, $scope, $breakdown, $totalColumns),
            ];
        });
    }

    /**
     * @param  list<string>  $columns
     * @return list<array{name: string, detail: ?string, sums: array<string, int>, calls: int, avg_ms: ?float, p95_ms: ?float, total_ms: ?float}>
     */
    private function rows(ConnectionInterface $db, ApmScope $scope, Breakdown $breakdown, array $columns): array
    {
        $select = [
            "{$breakdown->name} AS name",
            ($breakdown->detail ?? 'NULL').' AS detail',
            ...array_map(fn (string $column): string => "SUM({$column}) AS {$column}", $columns),
        ];

        if ($breakdown->durations) {
            $select[] = 'SUM(total_duration) AS total_duration, MIN(min_duration) AS min_duration, MAX(max_duration) AS max_duration';
            $select[] = $breakdown->sketch ? 'nightowl_ddsketch_agg(sketch) AS sketch' : 'NULL AS sketch';
        }

        $rows = Rollups::rows($db->select(
            'SELECT '.implode(', ', $select).' FROM '.$scope->table($breakdown->type)
            .' WHERE '.Rollups::whereSql()
            ." GROUP BY {$breakdown->groupBy} ORDER BY {$breakdown->orderBy} DESC NULLS LAST LIMIT ".self::GROUPS,
            Rollups::where($scope),
        ));

        return array_map(function (object $row) use ($breakdown, $columns): array {
            $calls = (int) $row->call_count;
            $durations = $breakdown->durations ? Rollups::durations($row, $calls) : null;

            return [
                'name' => (string) $row->name,
                'detail' => $row->detail === null ? null : (string) $row->detail,
                'sums' => array_map(fn (string $column): int => (int) $row->{$column}, array_combine($columns, $columns)),
                'calls' => $calls,
                'avg_ms' => $durations['avg_ms'] ?? null,
                'p95_ms' => $durations['p95_ms'] ?? null,
                'total_ms' => $breakdown->durations ? Sketch::ms($row->total_duration) : null,
            ];
        }, $rows);
    }
}
