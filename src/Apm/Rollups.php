<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Shared SQL for NightOwl's rollup tables: the scope's rows of one type,
 * summed per chart bucket or per group. Column lists come from the
 * read classes, never from input.
 */
final class Rollups
{
    /**
     * A select's rows as the stdClass objects the default fetch mode gives.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<stdClass>
     */
    public static function rows(array $rows): array
    {
        return array_values(array_filter($rows, fn (mixed $row): bool => $row instanceof stdClass));
    }

    /** A selectOne's row, or null. */
    public static function row(mixed $row): ?stdClass
    {
        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Sums per chart bucket over the scope, with every bucket present (empty
     * ones as zeros). With $sketch, each bucket also has p95_ms.
     *
     * @param  list<string>  $sums  columns to SUM
     * @param  array<string, string>  $filters  column => value, ANDed (columns from code only)
     * @return array<string, array<string, float|int|null>> bucket => column => value
     */
    public static function series(ConnectionInterface $db, ApmScope $scope, string $type, array $sums, bool $sketch = false, array $filters = []): array
    {
        $select = array_map(fn (string $column): string => "COALESCE(SUM({$column}), 0) AS {$column}", $sums);

        if ($sketch) {
            $select[] = 'nightowl_ddsketch_agg(sketch) AS sketch, MIN(min_duration) AS min_duration, MAX(max_duration) AS max_duration';
        }

        $rows = Rollups::rows($db->select(
            'SELECT date_bin(make_interval(secs => ?), bucket_start, TIMESTAMP \'2000-01-01\') AS bucket, '.implode(', ', $select)
            .' FROM '.$scope->table($type)
            .' WHERE '.self::whereSql($filters)
            .' GROUP BY 1',
            [$scope->range->bucketSeconds(), ...self::where($scope), ...array_values($filters)],
        ));

        $empty = array_fill_keys($sums, 0) + ($sketch ? ['p95_ms' => null] : []);
        $series = array_fill_keys($scope->buckets(), $empty);

        foreach ($rows as $row) {
            $bucket = substr((string) $row->bucket, 0, 19);

            if (! isset($series[$bucket])) {
                continue;
            }

            foreach ($sums as $column) {
                $series[$bucket][$column] = (int) $row->{$column};
            }

            if ($sketch) {
                $series[$bucket]['p95_ms'] = Sketch::percentileMs($row->sketch, 0.95, $row->min_duration, $row->max_duration);
            }
        }

        return $series;
    }

    /**
     * Sums over the whole scope, with avg_ms, p50_ms, p95_ms and p99_ms when
     * the type has durations.
     *
     * @param  list<string>  $sums
     * @param  array<string, string>  $filters  column => value, ANDed (columns from code only)
     * @return array<string, float|int|null>
     */
    public static function totals(ConnectionInterface $db, ApmScope $scope, string $type, array $sums, bool $durations = false, array $filters = []): array
    {
        $select = array_map(fn (string $column): string => "COALESCE(SUM({$column}), 0) AS {$column}", $sums);

        if ($durations) {
            $select[] = 'COALESCE(SUM(total_duration), 0) AS total_duration, nightowl_ddsketch_agg(sketch) AS sketch, MIN(min_duration) AS min_duration, MAX(max_duration) AS max_duration';
        }

        $row = Rollups::row($db->selectOne(
            'SELECT '.implode(', ', $select).' FROM '.$scope->table($type)
            .' WHERE '.self::whereSql($filters),
            [...self::where($scope), ...array_values($filters)],
        ));

        $totals = [];

        foreach ($sums as $column) {
            $totals[$column] = (int) ($row->{$column} ?? 0);
        }

        if ($durations) {
            $totals += self::durations($row, (int) ($row->call_count ?? 0));
        }

        return $totals;
    }

    /**
     * Duration figures of a row that selected total_duration, sketch,
     * min_duration and max_duration.
     *
     * @return array{avg_ms: ?float, p50_ms: ?float, p95_ms: ?float, p99_ms: ?float, max_ms: ?float}
     */
    public static function durations(?stdClass $row, int $calls): array
    {
        if ($row === null || $calls === 0) {
            return ['avg_ms' => null, 'p50_ms' => null, 'p95_ms' => null, 'p99_ms' => null, 'max_ms' => null];
        }

        return [
            'avg_ms' => Sketch::ms(((int) $row->total_duration) / $calls),
            'p50_ms' => Sketch::percentileMs($row->sketch, 0.50, $row->min_duration, $row->max_duration),
            'p95_ms' => Sketch::percentileMs($row->sketch, 0.95, $row->min_duration, $row->max_duration),
            'p99_ms' => Sketch::percentileMs($row->sketch, 0.99, $row->min_duration, $row->max_duration),
            'max_ms' => Sketch::ms($row->max_duration),
        ];
    }

    /**
     * The WHERE clause of a scoped rollup query: environment and range, then the
     * filters' columns (bound in the same order by the caller).
     *
     * @param  array<string, string>  $filters
     */
    public static function whereSql(array $filters = []): string
    {
        $where = 'environment = ? AND bucket_start >= ? AND bucket_start < ?';

        foreach (array_keys($filters) as $column) {
            $where .= " AND {$column} = ?";
        }

        return $where;
    }

    /**
     * The WHERE bindings every scoped rollup query takes: environment, from, to.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function where(ApmScope $scope): array
    {
        return [$scope->environment, $scope->from->format('Y-m-d H:i:s'), $scope->to->format('Y-m-d H:i:s')];
    }
}
