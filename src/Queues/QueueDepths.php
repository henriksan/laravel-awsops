<?php

declare(strict_types=1);

namespace LaravelAwsOps\Queues;

use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Redis\ReadOnlyRedis;
use LaravelAwsOps\Redis\ReadOnlyViolation;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * Queue lengths of one app, from Laravel's Redis queue keys:
 * <prefix>queues:<name> (list, waiting), …:delayed and …:reserved (sorted
 * sets), on the server of each queue group's redis_connection.
 *
 * An app without queues reads nothing.
 */
final class QueueDepths
{
    public function __construct(private readonly AwsApp $app) {}

    /**
     * @return ReadOutcome data: list<QueueDepth>
     */
    public function read(): ReadOutcome
    {
        if ($this->app->queues === []) {
            return ReadOutcome::ok([]);
        }

        try {
            $depths = [];

            foreach ($this->app->queues as $key => $group) {
                $redis = ReadOnlyRedis::forConnection($group['redis_connection']);

                foreach ($group['queues'] as $queue) {
                    $base = $group['redis_prefix'].'queues:'.$queue;

                    $depths[] = new QueueDepth(
                        service: (string) $key,
                        label: $group['label'],
                        queue: $queue,
                        pending: $redis->llen($base),
                        delayed: $redis->zcard($base.':delayed'),
                        reserved: $redis->zcard($base.':reserved'),
                    );
                }
            }

            return ReadOutcome::ok($depths);
        } catch (ReadOnlyViolation $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return ReadOutcome::unavailable('Redis is not reachable: '.class_basename($exception).'.');
        }
    }
}
