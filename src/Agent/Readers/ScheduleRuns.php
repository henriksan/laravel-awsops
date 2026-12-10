<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Readers;

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The last run of each scheduled task, which Laravel does not record. With
 * the agent on, the scheduler's events land here, in the agent cache store
 * (shared by every instance). Each listener fails open: nothing it does
 * ever throws into the scheduler.
 *
 * A task is labelled by its description, its artisan command name,
 * "closure" or "command"; a shell command line is never stored, since it
 * may carry credentials.
 */
final class ScheduleRuns
{
    public const string CacheKey = 'ops-agent:schedule-runs';

    public const int MaxTasks = 100;

    public function finished(ScheduledTaskFinished $event): void
    {
        self::record($event->task, self::statusFromExitCode($event->task), (int) round($event->runtime * 1000));
    }

    public function backgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        self::record($event->task, self::statusFromExitCode($event->task), null);
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        self::record($event->task, 'failed', null);
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        self::record($event->task, 'skipped', null);
    }

    /**
     * The recorded runs, sorted by task label.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $runs = array_values(array_filter((array) self::store()->get(self::CacheKey, []), is_array(...)));

        usort($runs, static fn (array $a, array $b): int => strcmp((string) ($a['task'] ?? ''), (string) ($b['task'] ?? '')));

        return $runs;
    }

    /**
     * The label a task is shown under; never the raw command line.
     */
    public static function label(Event $task): string
    {
        if (is_string($task->description) && trim($task->description) !== '') {
            return mb_substr(trim($task->description), 0, 255);
        }

        $command = is_string($task->command) ? $task->command : '';

        if (preg_match('/\'artisan\'\s+([a-z][a-z0-9:_-]*)/', $command, $match) === 1
            || preg_match('/"artisan"\s+([a-z][a-z0-9:_-]*)/', $command, $match) === 1) {
            return $match[1];
        }

        return $task instanceof CallbackEvent ? 'closure' : 'command';
    }

    private static function statusFromExitCode(Event $task): string
    {
        return $task->exitCode === null || $task->exitCode === 0 ? 'succeeded' : 'failed';
    }

    private static function record(Event $task, string $status, ?int $runtimeMs): void
    {
        try {
            $entry = [
                'task' => self::label($task),
                'expression' => mb_substr($task->expression, 0, 255),
                'status' => $status,
                'exit_code' => is_int($task->exitCode) ? $task->exitCode : null,
                'runtime_ms' => $runtimeMs,
                'finished_at' => Carbon::now()->format('Y-m-d\TH:i:s.uP'),
            ];
            $key = sha1($task->mutexName());
            $store = self::store();
            $locks = $store->getStore();

            if (! $locks instanceof LockProvider) {
                return;
            }

            $locks->lock(self::CacheKey.':lock', 5)->block(2, static function () use ($store, $key, $entry): void {
                $runs = array_filter((array) $store->get(self::CacheKey, []), is_array(...));
                $runs[$key] = $entry;

                uasort($runs, static fn (array $a, array $b): int => strcmp((string) ($b['finished_at'] ?? ''), (string) ($a['finished_at'] ?? '')));

                $store->forever(self::CacheKey, array_slice($runs, 0, self::MaxTasks, true));
            });
        } catch (Throwable) {
            // Fail open: the scheduler must never notice the agent.
        }
    }

    private static function store(): Repository
    {
        $store = config('ops.agent.cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }
}
