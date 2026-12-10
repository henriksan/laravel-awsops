<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use InvalidArgumentException;

/**
 * One app's AWS settings from ops.aws.apps, normalised. Nested values keep
 * the config's snake_case keys.
 */
final readonly class AwsApp
{
    /**
     * @param  array<string, array{label: string, service: string, container: string, log_group: ?string, stream_prefix: ?string}>  $services
     * @param  array<string, array{label: string, redis_connection: string, redis_prefix: string, queues: list<string>}>  $queues
     * @param  array<string, array{label: string, replication_group: string, redis_connection: string, memory_warning_percent: int}>  $redisGroups
     * @param  list<string>  $alarmPrefixes
     * @param  array<string, list<string>>  $costTags
     * @param  array<string, array{label: string, secret: string, restart_service: ?string, note: ?string}>  $secrets
     * @param  array<string, array{label: string, log_group: string, stream_prefix: ?string}>  $logSources  log groups registered without a service (registry-built apps only)
     */
    public function __construct(
        public string $id,
        public string $region,
        public ?string $roleArn,
        public ?string $cluster,
        public array $services,
        public array $queues,
        public array $redisGroups,
        public ?string $auroraCluster,
        public array $alarmPrefixes,
        public array $costTags,
        public ?string $selfService = null,
        public ?string $nodeHealthLogGroup = null,
        public ?string $loadBalancer = null,
        public array $secrets = [],
        public array $logSources = [],
    ) {}

    /**
     * Normalise one app's config. Throws InvalidArgumentException naming the
     * config path, never a configured value.
     *
     * @param  array<mixed>  $config
     */
    public static function fromArray(string $id, string $region, array $config): self
    {
        $path = "ops.aws.apps.{$id}";

        $roleArn = self::optionalString($config, 'role_arn', $path);

        if ($roleArn !== null && preg_match(AwsApps::RoleArnPattern, $roleArn) !== 1) {
            throw new InvalidArgumentException("{$path}.role_arn: not an IAM role ARN.");
        }

        $services = [];

        foreach (self::keyedArrays($config, 'services', $path) as $key => $service) {
            $at = "{$path}.services.{$key}";
            $services[$key] = [
                'label' => self::optionalString($service, 'label', $at) ?? $key,
                'service' => self::requiredString($service, 'service', $at),
                'container' => self::requiredString($service, 'container', $at),
                'log_group' => self::optionalString($service, 'log_group', $at),
                'stream_prefix' => self::optionalString($service, 'stream_prefix', $at),
            ];
        }

        $nodeHealth = $config['node_health'] ?? [];

        if (! is_array($nodeHealth)) {
            throw new InvalidArgumentException("{$path}.node_health: an array.");
        }

        $selfService = self::optionalString($config, 'self_service', $path);

        if ($selfService !== null && ! array_key_exists($selfService, $services)) {
            throw new InvalidArgumentException("{$path}.self_service: not a key of services.");
        }

        $queues = [];

        foreach (self::keyedArrays($config, 'queues', $path) as $key => $queue) {
            $at = "{$path}.queues.{$key}";
            $queues[$key] = [
                'label' => self::optionalString($queue, 'label', $at) ?? $key,
                'redis_connection' => self::optionalString($queue, 'redis_connection', $at) ?? 'default',
                'redis_prefix' => self::optionalString($queue, 'redis_prefix', $at) ?? '',
                'queues' => array_key_exists('queues', $queue) ? self::stringList($queue['queues'], "{$at}.queues") : ['default'],
            ];
        }

        $redisGroups = [];

        foreach (self::keyedArrays($config, 'redis_groups', $path) as $key => $group) {
            $at = "{$path}.redis_groups.{$key}";
            $redisGroups[$key] = [
                'label' => self::optionalString($group, 'label', $at) ?? $key,
                'replication_group' => self::requiredString($group, 'replication_group', $at),
                'redis_connection' => self::optionalString($group, 'redis_connection', $at) ?? 'default',
                'memory_warning_percent' => self::percent($group['memory_warning_percent'] ?? null, "{$at}.memory_warning_percent", 75),
            ];
        }

        $secrets = [];

        foreach (self::keyedArrays($config, 'secrets', $path) as $key => $secret) {
            $at = "{$path}.secrets.{$key}";
            $restartService = self::optionalString($secret, 'restart_service', $at);

            if ($restartService !== null && ! array_key_exists($restartService, $services)) {
                throw new InvalidArgumentException("{$at}.restart_service: not a key of services.");
            }

            $secrets[$key] = [
                'label' => self::optionalString($secret, 'label', $at) ?? $key,
                'secret' => self::requiredString($secret, 'secret', $at),
                'restart_service' => $restartService,
                'note' => self::optionalString($secret, 'note', $at),
            ];
        }

        $alarmPrefixes = array_key_exists('alarm_prefixes', $config)
            ? self::stringList($config['alarm_prefixes'], "{$path}.alarm_prefixes")
            : [];

        return new self(
            id: $id,
            region: $region,
            roleArn: $roleArn,
            cluster: self::optionalString($config, 'cluster', $path),
            services: $services,
            queues: $queues,
            redisGroups: $redisGroups,
            auroraCluster: self::optionalString($config, 'aurora_cluster', $path),
            alarmPrefixes: $alarmPrefixes,
            costTags: self::costTags($config, $path),
            selfService: $selfService,
            nodeHealthLogGroup: self::optionalString($nodeHealth, 'log_group', "{$path}.node_health"),
            loadBalancer: self::optionalString($nodeHealth, 'load_balancer', "{$path}.node_health"),
            secrets: $secrets,
        );
    }

    /**
     * Trimmed string, or null when absent, null or empty.
     *
     * @param  array<mixed>  $from
     */
    private static function optionalString(array $from, string $key, string $path): ?string
    {
        $value = $from[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("{$path}.{$key}: a string.");
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<mixed>  $from
     */
    private static function requiredString(array $from, string $key, string $path): string
    {
        return self::optionalString($from, $key, $path)
            ?? throw new InvalidArgumentException("{$path}.{$key}: required.");
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("{$path}: a list of strings.");
        }

        $list = [];

        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new InvalidArgumentException("{$path}: a list of non-empty strings.");
            }

            $list[] = trim($item);
        }

        return $list;
    }

    private static function percent(mixed $value, string $path, int $default): int
    {
        if ($value === null) {
            return $default;
        }

        if (is_string($value) && preg_match('/\A\d{1,3}\z/', trim($value)) === 1) {
            $value = (int) trim($value);
        }

        if (! is_int($value) || $value < 1 || $value > 100) {
            throw new InvalidArgumentException("{$path}: a whole number from 1 to 100.");
        }

        return $value;
    }

    /**
     * Arrays keyed by non-empty string; absent or null means none.
     *
     * @param  array<mixed>  $from
     * @return array<string, array<mixed>>
     */
    private static function keyedArrays(array $from, string $key, string $path): array
    {
        $value = $from[$key] ?? [];

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException("{$path}.{$key}: an array keyed by name.");
        }

        $entries = [];

        foreach ($value as $name => $entry) {
            // PHP turns a digit-only key such as "1" into an int.
            $name = (string) $name;

            if (trim($name) === '') {
                throw new InvalidArgumentException("{$path}.{$key}: keys must be non-empty names.");
            }

            if (! is_array($entry)) {
                throw new InvalidArgumentException("{$path}.{$key}.{$name}: an array.");
            }

            $entries[$name] = $entry;
        }

        return $entries;
    }

    /**
     * @param  array<mixed>  $config
     * @return array<string, list<string>>
     */
    private static function costTags(array $config, string $path): array
    {
        $filters = $config['cost_filters'] ?? [];

        if (! is_array($filters)) {
            throw new InvalidArgumentException("{$path}.cost_filters: an array.");
        }

        $tags = $filters['tags'] ?? [];

        if (! is_array($tags)) {
            throw new InvalidArgumentException("{$path}.cost_filters.tags: tag key => list of values.");
        }

        $parsed = [];

        foreach ($tags as $tag => $values) {
            $tag = (string) $tag;

            if (trim($tag) === '') {
                throw new InvalidArgumentException("{$path}.cost_filters.tags: tag keys must be non-empty.");
            }

            $parsed[$tag] = self::stringList($values, "{$path}.cost_filters.tags");
        }

        return $parsed;
    }
}
