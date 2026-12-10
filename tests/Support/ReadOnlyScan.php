<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Aws\AwsClient;
use LaravelAwsOps\Aws\AwsAppClients;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * A static scan for AWS SDK operations in source code, for ReadOnlyTest
 * (ported from the module's read-only arch test). An SDK client turns
 * `->describeServices(…)` into DescribeServices, so any method call or
 * paginator named like an operation of the package's clients counts.
 */
final class ReadOnlyScan
{
    /** The AwsAppClients accessors, as a regex alternation. */
    private const string Accessors = 'ecs|applicationAutoScaling|cloudWatchLogs|cloudWatch|rds|elastiCache|costExplorer';

    /**
     * The AwsAppClients accessors that return an SDK client, with the class each returns.
     *
     * @return array<string, class-string<AwsClient>>
     */
    public static function accessors(): array
    {
        $accessors = [];

        foreach ((new ReflectionClass(AwsAppClients::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), AwsClient::class)) {
                /** @var class-string<AwsClient> $class */
                $class = $type->getName();
                $accessors[$method->getName()] = $class;
            }
        }

        return $accessors;
    }

    /**
     * Every operation of the clients' API models, keyed by name (StopTask => true).
     *
     * @return array<string, true>
     */
    public static function operationNames(AwsAppClients $clients): array
    {
        $names = [];

        foreach (array_keys(self::accessors()) as $accessor) {
            /** @var AwsClient $client */
            $client = $clients->{$accessor}();

            foreach (array_keys($client->getApi()->getOperations()) as $operation) {
                $names[(string) $operation] = true;
            }
        }

        return $names;
    }

    /**
     * The known operations a source calls: method calls (->stopTask(…)) and
     * paginators (getPaginator('ListTasks')) whose ucfirst() is an operation.
     *
     * @param  array<string, true>  $operations
     * @return list<string>
     */
    public static function operationsCalled(string $source, array $operations): array
    {
        preg_match_all('/->\s*(\w+)\s*\(/', $source, $calls);
        preg_match_all('/getPaginator\(\s*[\'"](\w+)[\'"]/', $source, $paginators);

        $found = [];

        foreach ([...$calls[1], ...$paginators[1]] as $method) {
            $operation = ucfirst($method);

            if (isset($operations[$operation])) {
                $found[] = $operation;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The operations a source sends through a named accessor:
     * `->cloudWatch()->putMetricAlarm(` and `->ecs()->getPaginator('ListTasks'`.
     *
     * @return list<array{0: string, 1: string}> [accessor, Operation]
     */
    public static function clientCalls(string $source): array
    {
        $accessors = self::Accessors;
        preg_match_all("/->\\s*({$accessors})\\(\\)\\s*->\\s*(\\w+)\\s*\\(/", $source, $calls, PREG_SET_ORDER);
        preg_match_all("/->\\s*({$accessors})\\(\\)\\s*->\\s*getPaginator\\(\\s*['\"](\\w+)['\"]/", $source, $paginators, PREG_SET_ORDER);

        $pairs = [];

        foreach ($calls as $call) {
            if ($call[2] !== 'getPaginator') {
                $pairs[] = [$call[1], ucfirst($call[2])];
            }
        }

        foreach ($paginators as $paginator) {
            $pairs[] = [$paginator[1], ucfirst($paginator[2])];
        }

        return $pairs;
    }
}
