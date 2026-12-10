<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Readers;

use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\Requirements;
use Throwable;

/**
 * Laravel Horizon's status, workload and job counts, when Horizon is
 * installed. Its repositories are resolved by contract name, never by
 * import, so the agent loads without Horizon, and only methods that exist
 * in the installed major are called.
 */
final class HorizonReader
{
    public const string Masters = 'Laravel\Horizon\Contracts\MasterSupervisorRepository';

    public const string Workload = 'Laravel\Horizon\Contracts\WorkloadRepository';

    public const string Jobs = 'Laravel\Horizon\Contracts\JobRepository';

    public function read(): ReadOutcome
    {
        if (! Requirements::horizonInstalled()) {
            return ReadOutcome::ok(['installed' => false]);
        }

        try {
            $masters = self::masters(app(self::Masters));

            return ReadOutcome::ok([
                'installed' => true,
                'status' => self::status($masters),
                'masters' => count($masters),
                'workload' => self::workload(app(self::Workload)),
                'jobs' => self::jobs(app(self::Jobs)),
            ]);
        } catch (Throwable) {
            return ReadOutcome::unavailable('Horizon did not answer.');
        }
    }

    /**
     * @return list<mixed>
     */
    private static function masters(object $repository): array
    {
        return method_exists($repository, 'all') ? array_values((array) $repository->all()) : [];
    }

    /**
     * @param  list<mixed>  $masters
     */
    private static function status(array $masters): string
    {
        if ($masters === []) {
            return 'inactive';
        }

        foreach ($masters as $master) {
            if ((((array) $master)['status'] ?? null) !== 'paused') {
                return 'running';
            }
        }

        return 'paused';
    }

    /**
     * @return list<array{name: string|null, length: int, wait: int, processes: int}>
     */
    private static function workload(object $repository): array
    {
        if (! method_exists($repository, 'get')) {
            return [];
        }

        $workload = [];

        foreach ((array) $repository->get() as $queue) {
            $queue = (array) $queue;

            $workload[] = [
                'name' => is_string($queue['name'] ?? null) ? mb_substr($queue['name'], 0, 255) : null,
                'length' => self::int($queue['length'] ?? null),
                'wait' => self::int($queue['wait'] ?? null),
                'processes' => self::int($queue['processes'] ?? null),
            ];
        }

        return $workload;
    }

    /**
     * @return array{recent: int|null, failed_recent: int|null, pending: int|null}
     */
    private static function jobs(object $repository): array
    {
        $count = static fn (string $method): ?int => method_exists($repository, $method)
            ? self::int($repository->{$method}())
            : null;

        return [
            'recent' => $count('countRecent'),
            'failed_recent' => $count('countRecentlyFailed'),
            'pending' => $count('countPending'),
        ];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
