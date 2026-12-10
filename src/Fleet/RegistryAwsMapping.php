<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Models\OpsApp;

/**
 * The AWS mapping of a paired app: ops.aws.apps.{key} when that is
 * configured, else a thin AwsApp built from what the registry row holds,
 * else none.
 *
 * The thin mapping invents nothing: every registered service is a service
 * with no log group and no container name (the registry records neither),
 * every registered log group is its own log source "log:{n}", labelled
 * with its name. The n-th log group is never paired with the n-th
 * service, and the registry's queue names are not mapped (a paired app's
 * queues come through its agent). Entries edited into the database that
 * fail the registry's own patterns are dropped; a role ARN that is not
 * one means no mapping, never another role.
 */
final class RegistryAwsMapping
{
    public static function awsApp(OpsApp $row, AwsApps $apps): ?AwsApp
    {
        $key = (string) $row->key;

        if ($apps->has($key)) {
            return $apps->get($key);
        }

        $cluster = is_string($row->aws_cluster) && preg_match(AppRegistry::AwsNamePattern, $row->aws_cluster) === 1
            ? $row->aws_cluster
            : null;

        $services = [];

        foreach (self::matching($row->aws_services, AppRegistry::AwsNamePattern) as $name) {
            $services[$name] = [
                'label' => $name,
                'service' => $name,
                'container' => '',
                'log_group' => null,
                'stream_prefix' => null,
            ];
        }

        $logSources = [];

        foreach (self::matching($row->aws_log_groups, AppRegistry::LogGroupPattern) as $n => $group) {
            $logSources['log:'.($n + 1)] = [
                'label' => $group,
                'log_group' => $group,
                'stream_prefix' => null,
            ];
        }

        $roleArn = $row->aws_role_arn;

        if ($roleArn !== null && preg_match(AwsApps::RoleArnPattern, $roleArn) !== 1) {
            return null;
        }

        if ($cluster === null && $services === [] && $logSources === []) {
            return null;
        }

        return new AwsApp(
            id: $key,
            region: $apps->region(),
            roleArn: $roleArn,
            cluster: $cluster,
            services: $services,
            queues: [],
            redisGroups: [],
            auroraCluster: null,
            alarmPrefixes: [],
            costTags: [],
            logSources: $logSources,
        );
    }

    /** Where the app's mapping comes from: 'config', 'registry', or null for none. */
    public static function source(OpsApp $row, AwsApps $apps): ?string
    {
        if ($apps->has((string) $row->key)) {
            return 'config';
        }

        return self::awsApp($row, $apps) === null ? null : 'registry';
    }

    /**
     * The strings of a stored list that match the pattern, deduplicated, in order.
     *
     * @return list<string>
     */
    private static function matching(mixed $list, string $pattern): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            return [];
        }

        $kept = [];

        foreach ($list as $item) {
            if (is_string($item) && preg_match($pattern, $item) === 1 && ! in_array($item, $kept, true)) {
                $kept[] = $item;
            }
        }

        return $kept;
    }
}
