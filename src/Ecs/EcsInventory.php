<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * One app's ECS services (configured()) in its cluster: counts,
 * deployments, recent events and running tasks. An app without a cluster
 * reads nothing.
 *
 * Reads DescribeServices, ListTasks and DescribeTasks only. Task
 * definitions are never read: they carry the environment and secret
 * references. The revision and image digest come from the task itself.
 */
final class EcsInventory
{
    public const int EventLimit = 20;

    public const string NoCluster = 'No ECS cluster is configured for this app.';

    public function __construct(private readonly AwsAppClients $aws) {}

    /**
     * @return ReadOutcome data: list<ServiceStatus>
     */
    public function services(): ReadOutcome
    {
        $cluster = $this->aws->app->cluster;

        if ($cluster === null) {
            return ReadOutcome::unavailable(self::NoCluster);
        }

        return AwsRead::attempt('ecs', function () use ($cluster): array {
            $configured = self::configured($this->aws->app);

            $described = [];
            $result = $this->aws->ecs()->describeServices([
                'cluster' => $cluster,
                'services' => array_values(array_map(fn (array $service): string => $service['service'], $configured)),
            ]);

            foreach ($result['services'] ?? [] as $service) {
                $described[$service['serviceName']] = $service;
            }

            $statuses = [];

            foreach ($configured as $key => $service) {
                $statuses[] = $this->serviceStatus($cluster, (string) $key, $service, $described[$service['service']] ?? null);
            }

            return $statuses;
        });
    }

    /**
     * The app's services, keyed by their short name, in config order.
     *
     * @return array<string, array{label: string, service: string, container: string}>
     */
    public static function configured(AwsApp $app): array
    {
        $services = [];

        foreach ($app->services as $key => $service) {
            $services[$key] = [
                'label' => $service['label'],
                'service' => $service['service'],
                'container' => $service['container'],
            ];
        }

        return $services;
    }

    /**
     * Whether the configured service under this key is the one the console
     * runs on (the app's self_service; by ECS service name, so a renamed key
     * still counts). Actions refuse it, since stopping or restarting it
     * would kill the request doing it.
     */
    public static function isSelf(AwsApp $app, string $key): bool
    {
        if ($app->selfService === null) {
            return false;
        }

        $configured = self::configured($app);
        $self = $configured[$app->selfService]['service'] ?? null;
        $service = $configured[$key]['service'] ?? null;

        return $key === $app->selfService || ($service !== null && $service === $self);
    }

    /**
     * The ids of the service's tasks right now (ListTasks).
     *
     * @return ReadOutcome data: list<string>
     */
    public function taskIds(string $serviceName): ReadOutcome
    {
        $cluster = $this->aws->app->cluster;

        if ($cluster === null) {
            return ReadOutcome::unavailable(self::NoCluster);
        }

        return AwsRead::attempt('ecs', function () use ($cluster, $serviceName): array {
            $ids = [];

            foreach ($this->aws->ecs()->getPaginator('ListTasks', ['cluster' => $cluster, 'serviceName' => $serviceName]) as $page) {
                foreach ($page['taskArns'] ?? [] as $arn) {
                    $ids[] = (string) AwsValue::arnName($arn);
                }
            }

            return $ids;
        });
    }

    /**
     * @param  array{label: string, service: string, container: string}  $configured
     * @param  array<string, mixed>|null  $described
     */
    private function serviceStatus(string $cluster, string $key, array $configured, ?array $described): ServiceStatus
    {
        if ($described === null) {
            return new ServiceStatus($key, $configured['label'], $configured['service'], 'MISSING', 0, 0, 0, [], [], []);
        }

        $deployments = array_map(fn (array $deployment): Deployment => new Deployment(
            status: (string) ($deployment['status'] ?? ''),
            revision: AwsValue::arnName($deployment['taskDefinition'] ?? null),
            rolloutState: $deployment['rolloutState'] ?? null,
            desired: (int) ($deployment['desiredCount'] ?? 0),
            running: (int) ($deployment['runningCount'] ?? 0),
            pending: (int) ($deployment['pendingCount'] ?? 0),
            failedTasks: (int) ($deployment['failedTasks'] ?? 0),
            createdAt: AwsValue::time($deployment['createdAt'] ?? null),
            updatedAt: AwsValue::time($deployment['updatedAt'] ?? null),
        ), $described['deployments'] ?? []);

        $events = array_map(fn (array $event): array => [
            'at' => AwsValue::time($event['createdAt'] ?? null),
            'message' => (string) ($event['message'] ?? ''),
        ], array_slice($described['events'] ?? [], 0, self::EventLimit));

        return new ServiceStatus(
            key: $key,
            label: $configured['label'],
            name: $configured['service'],
            status: (string) ($described['status'] ?? ''),
            desired: (int) ($described['desiredCount'] ?? 0),
            running: (int) ($described['runningCount'] ?? 0),
            pending: (int) ($described['pendingCount'] ?? 0),
            deployments: array_values($deployments),
            tasks: $this->tasks($cluster, $configured),
            events: array_values($events),
            targetGroup: self::targetGroupSuffix($described['loadBalancers'][0]['targetGroupArn'] ?? null),
        );
    }

    /**
     * @param  array{label: string, service: string, container: string}  $configured
     * @return list<TaskStatus>
     */
    private function tasks(string $cluster, array $configured): array
    {
        $ecs = $this->aws->ecs();
        $arns = [];

        foreach ($ecs->getPaginator('ListTasks', ['cluster' => $cluster, 'serviceName' => $configured['service']]) as $page) {
            array_push($arns, ...($page['taskArns'] ?? []));
        }

        $tasks = [];

        foreach (array_chunk($arns, 100) as $chunk) {
            foreach ($ecs->describeTasks(['cluster' => $cluster, 'tasks' => $chunk])['tasks'] ?? [] as $task) {
                $tasks[] = $this->taskStatus($task, $configured['container']);
            }
        }

        usort($tasks, fn (TaskStatus $a, TaskStatus $b): int => ($a->startedAt?->getTimestamp() ?? PHP_INT_MAX) <=> ($b->startedAt?->getTimestamp() ?? PHP_INT_MAX));

        return $tasks;
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function taskStatus(array $task, string $containerName): TaskStatus
    {
        $containers = is_array($task['containers'] ?? null) ? $task['containers'] : [];
        $container = collect($containers)->firstWhere('name', $containerName) ?? [];

        return new TaskStatus(
            id: (string) AwsValue::arnName($task['taskArn'] ?? ''),
            arn: (string) ($task['taskArn'] ?? ''),
            lastStatus: (string) ($task['lastStatus'] ?? ''),
            desiredStatus: (string) ($task['desiredStatus'] ?? ''),
            healthStatus: (string) ($task['healthStatus'] ?? 'UNKNOWN'),
            revision: AwsValue::arnName($task['taskDefinitionArn'] ?? null),
            imageDigest: $container['imageDigest'] ?? null,
            image: $container['image'] ?? null,
            availabilityZone: $task['availabilityZone'] ?? null,
            privateIp: $container['networkInterfaces'][0]['privateIpv4Address'] ?? null,
            startedAt: AwsValue::time($task['startedAt'] ?? null),
            execEnabled: (bool) ($task['enableExecuteCommand'] ?? false),
            cpu: isset($task['cpu']) ? (string) $task['cpu'] : null,
            memory: isset($task['memory']) ? (string) $task['memory'] : null,
        );
    }

    /**
     * "arn:aws:elasticloadbalancing:…:targetgroup/my-app/0123" →
     * "targetgroup/my-app/0123".
     */
    public static function targetGroupSuffix(mixed $arn): ?string
    {
        if (! is_string($arn) || ($at = strpos($arn, 'targetgroup/')) === false) {
            return null;
        }

        return substr($arn, $at);
    }
}
