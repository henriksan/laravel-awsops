<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LaravelAwsOps\Agent\Readers\CacheReader;
use LaravelAwsOps\Agent\Readers\DatabaseReader;
use LaravelAwsOps\Agent\Readers\HorizonReader;
use LaravelAwsOps\Agent\Readers\QueueReader;
use LaravelAwsOps\Agent\Readers\ScheduleRuns;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * The agent's reads, as outcomes: the read endpoints answer with them and a
 * console reads its own app in-process through the same code. Every read
 * carries allow-listed fields only, and a read that throws is unavailable.
 */
final class AppReads
{
    public function health(): ReadOutcome
    {
        return ReadOutcome::ok([
            'database' => self::check(static fn (): mixed => DB::connection()->select('select 1')),
            'cache' => self::check(static fn (): mixed => Cache::store(config('ops.agent.cache_store'))->get('ops-agent:health')),
        ]);
    }

    public function queues(): ReadOutcome
    {
        return self::read('queues', static fn (): ReadOutcome => (new QueueReader)->read());
    }

    public function cache(): ReadOutcome
    {
        return self::read('cache', static fn (): ReadOutcome => (new CacheReader)->read());
    }

    public function database(): ReadOutcome
    {
        return self::read('database', static fn (): ReadOutcome => (new DatabaseReader(DB::connection()))->read());
    }

    public function schedule(): ReadOutcome
    {
        return self::read('schedule', static fn (): ReadOutcome => ReadOutcome::ok(['runs' => ScheduleRuns::all()]));
    }

    public function horizon(): ReadOutcome
    {
        return self::read('Horizon status', static fn (): ReadOutcome => (new HorizonReader)->read());
    }

    public function about(): ReadOutcome
    {
        return self::read('app', static fn (): ReadOutcome => ReadOutcome::ok([
            'env' => (string) app()->environment(),
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'package' => self::packageVersion(),
            'deploy_commit' => self::deployCommit(),
        ]));
    }

    /**
     * @param  Closure(): ReadOutcome  $reader
     */
    private static function read(string $name, Closure $reader): ReadOutcome
    {
        try {
            return $reader();
        } catch (Throwable) {
            return ReadOutcome::unavailable("The {$name} could not be read.");
        }
    }

    private static function packageVersion(): ?string
    {
        try {
            return InstalledVersions::getPrettyVersion('henriksan/laravel-awsops');
        } catch (Throwable) {
            return null;
        }
    }

    /** ops.agent.deploy_commit, lower-cased, when it is 7-40 hex characters. */
    private static function deployCommit(): ?string
    {
        $commit = config('ops.agent.deploy_commit');

        return is_string($commit) && preg_match('/^[0-9a-f]{7,40}\z/i', $commit) === 1 ? strtolower($commit) : null;
    }

    private static function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable) {
            return 'unavailable';
        }
    }
}
