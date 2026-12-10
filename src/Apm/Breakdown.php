<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

/**
 * How one Application page breaks a rollup type down: which columns group
 * it, what names a group, which counters it sums, how its chart and table
 * look. Jobs, Commands, Scheduled tasks, Queries, Cache and Outgoing are
 * each one Breakdown read by BreakdownRead and drawn by pages.apm.breakdown.
 * Every SQL fragment here is code, never input: forType() maps only the
 * names in Types onto the factories, and those names are all the agent
 * accepts.
 */
final readonly class Breakdown
{
    /** The breakdown types an APM request may name. */
    public const array Types = ['job', 'command', 'scheduled_task', 'query', 'cache', 'outgoing_request'];

    /**
     * @param  string  $type  the rollup type: nightowl_{type}_rollups
     * @param  string  $groupBy  the GROUP BY columns
     * @param  string  $name  SQL for a group's name (an aggregate)
     * @param  string|null  $detail  SQL for a group's second line, or null
     * @param  array<string, string>  $sums  column => table heading
     * @param  bool  $durations  whether the type has total_duration and sketches
     * @param  string  $orderBy  SQL to order the groups by, descending
     * @param  array<string, array{0: string, 1: string}>  $chart  column => [label, colour], stacked
     * @param  list<string>  $warn  sum columns shown red when above zero
     */
    public function __construct(
        public string $type,
        public string $heading,
        public string $groupBy,
        public string $name,
        public ?string $detail,
        public array $sums,
        public bool $durations,
        public string $orderBy,
        public array $chart,
        public array $warn = [],
        public bool $sketch = true,
    ) {}

    /** The breakdown for one of Types, or null for any other name. */
    public static function forType(string $type): ?self
    {
        return match ($type) {
            'job' => self::jobs(),
            'command' => self::commands(),
            'scheduled_task' => self::scheduledTasks(),
            'query' => self::queries(),
            'cache' => self::cache(),
            'outgoing_request' => self::outgoing(),
            default => null,
        };
    }

    public static function jobs(): self
    {
        return new self(
            type: 'job',
            heading: 'Jobs',
            groupBy: 'group_hash',
            name: 'MAX(job_class)',
            detail: "'queue ' || MAX(queue)",
            sums: ['queued_count' => 'Queued', 'processed_count' => 'Processed', 'released_count' => 'Released', 'failed_count' => 'Failed'],
            durations: true,
            orderBy: 'SUM(call_count)',
            chart: ['processed_count' => ['Processed', '#16a34a'], 'released_count' => ['Released', '#f59e0b'], 'failed_count' => ['Failed', '#dc2626']],
            warn: ['failed_count'],
        );
    }

    public static function commands(): self
    {
        return new self(
            type: 'command',
            heading: 'Commands',
            groupBy: 'group_hash',
            name: 'MAX(command)',
            detail: null,
            sums: ['call_count' => 'Runs', 'successful_count' => 'Succeeded', 'unsuccessful_count' => 'Failed'],
            durations: true,
            orderBy: 'SUM(call_count)',
            chart: ['successful_count' => ['Succeeded', '#16a34a'], 'unsuccessful_count' => ['Failed', '#dc2626']],
            warn: ['unsuccessful_count'],
        );
    }

    public static function scheduledTasks(): self
    {
        return new self(
            type: 'scheduled_task',
            heading: 'Scheduled tasks',
            groupBy: 'group_hash',
            name: 'MAX(command)',
            detail: 'MAX(expression)',
            sums: ['call_count' => 'Runs', 'processed_count' => 'Processed', 'skipped_count' => 'Skipped', 'failed_count' => 'Failed'],
            durations: true,
            orderBy: 'SUM(call_count)',
            chart: ['processed_count' => ['Processed', '#16a34a'], 'skipped_count' => ['Skipped', '#94a3b8'], 'failed_count' => ['Failed', '#dc2626']],
            warn: ['failed_count'],
        );
    }

    public static function queries(): self
    {
        return new self(
            type: 'query',
            heading: 'Queries',
            groupBy: 'group_hash',
            name: 'MAX(sql_query)',
            detail: "'connection ' || MAX(connection)",
            sums: ['call_count' => 'Calls'],
            durations: true,
            orderBy: 'SUM(total_duration)',
            chart: ['call_count' => ['Queries', '#6366f1']],
        );
    }

    public static function cache(): self
    {
        return new self(
            type: 'cache',
            heading: 'Cache keys',
            groupBy: 'key, store',
            name: 'MAX(key)',
            detail: "'store ' || MAX(store)",
            sums: ['hits' => 'Hits', 'misses' => 'Misses', 'writes' => 'Writes', 'deletes' => 'Deletes', 'fails' => 'Failures'],
            durations: false,
            orderBy: 'SUM(call_count)',
            chart: ['hits' => ['Hits', '#16a34a'], 'misses' => ['Misses', '#f59e0b'], 'writes' => ['Writes', '#6366f1'], 'fails' => ['Failures', '#dc2626']],
            warn: ['fails'],
            sketch: false,
        );
    }

    public static function outgoing(): self
    {
        return new self(
            type: 'outgoing_request',
            heading: 'Outgoing requests by host',
            groupBy: 'group_hash',
            name: 'MAX(host)',
            detail: null,
            sums: ['call_count' => 'Calls', 'success_count' => '2xx/3xx', 'client_error_count' => '4xx', 'server_error_count' => '5xx'],
            durations: true,
            orderBy: 'SUM(call_count)',
            chart: ['success_count' => ['2xx/3xx', '#16a34a'], 'client_error_count' => ['4xx', '#f59e0b'], 'server_error_count' => ['5xx', '#dc2626']],
            warn: ['server_error_count'],
        );
    }
}
