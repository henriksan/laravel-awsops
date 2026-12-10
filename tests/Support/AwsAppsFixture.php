<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

/**
 * ops.aws configurations for tests. The platform values are those of the
 * platform module's config/infra-ops.php, so assertions ported with its
 * collectors stay unchanged.
 */
final class AwsAppsFixture
{
    /**
     * @return array<string, mixed>
     */
    public static function platform(): array
    {
        return [
            'cluster' => 'rhoaws',
            'services' => [
                'rho' => [
                    'label' => 'RHO',
                    'service' => 'rhoaws',
                    'container' => 'rho',
                    'log_group' => '/ecs/rhoaws',
                    'stream_prefix' => 'rho/',
                ],
                'platform' => [
                    'label' => 'Platform',
                    'service' => 'rhoaws-platform',
                    'container' => 'platform',
                    'log_group' => '/ecs/rhoaws-platform',
                    'stream_prefix' => 'platform/',
                ],
                'platform-ops' => [
                    'label' => 'Platform ops',
                    'service' => 'rhoaws-platform-ops',
                    'container' => 'platform',
                    'log_group' => '/ecs/rhoaws-platform',
                    'stream_prefix' => 'ops/',
                ],
                'portal' => [
                    'label' => 'Portal',
                    'service' => 'rhoaws-portal',
                    'container' => 'portal',
                    'log_group' => '/ecs/rhoaws-portal',
                    'stream_prefix' => 'portal/',
                ],
            ],
            'self_service' => 'platform-ops',
            'queues' => [
                'rho' => [
                    'label' => 'RHO',
                    'redis_connection' => 'default',
                    'redis_prefix' => 'rho_database_',
                    'queues' => ['default'],
                ],
                'platform' => [
                    'label' => 'Platform',
                    'redis_connection' => 'queue',
                    'redis_prefix' => 'platform_database_',
                    'queues' => ['default'],
                ],
            ],
            'redis_groups' => [
                'main' => [
                    'label' => 'Valkey',
                    'replication_group' => 'rhoaws-redis',
                    'redis_connection' => 'default',
                    'memory_warning_percent' => 75,
                ],
            ],
            'aurora_cluster' => 'rhoaws-aurora',
            'alarm_prefixes' => ['rhoaws-ops-'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function shop(): array
    {
        return [
            'role_arn' => 'arn:aws:iam::111111111111:role/shop-ops-read',
            'cluster' => 'shop',
            'services' => [
                'web' => [
                    'label' => 'Web',
                    'service' => 'shop-web',
                    'container' => 'web',
                    'log_group' => '/ecs/shop',
                    'stream_prefix' => 'web/',
                ],
                'worker' => [
                    'label' => 'Worker',
                    'service' => 'shop-worker',
                    'container' => 'worker',
                ],
            ],
            'queues' => [
                'web' => [
                    'label' => 'Web',
                    'redis_connection' => 'shop-queue',
                    'redis_prefix' => 'shop_database_',
                    'queues' => ['default', 'emails'],
                ],
            ],
            'redis_groups' => [
                'cache' => [
                    'label' => 'Cache',
                    'replication_group' => 'shop-redis',
                    'redis_connection' => 'shop-cache',
                    'memory_warning_percent' => 80,
                ],
            ],
            'aurora_cluster' => 'shop-aurora',
            'alarm_prefixes' => ['shop-ops-', 'shop-db-'],
            'cost_filters' => ['tags' => ['Project' => ['shop']]],
        ];
    }

    /**
     * @return array{region: string, apps: array<string, array<string, mixed>>}
     */
    public static function twoApps(): array
    {
        return ['region' => 'eu-central-1', 'apps' => ['platform' => self::platform(), 'shop' => self::shop()]];
    }

    /**
     * twoApps() for the isolation tests: platform gets a cost tag (an
     * untagged app reads the whole account's costs), and both apps an ALB.
     *
     * @return array{region: string, apps: array<string, array<string, mixed>>}
     */
    public static function isolated(): array
    {
        $config = self::twoApps();
        $config['apps']['platform']['cost_filters'] = ['tags' => ['Project' => ['platform']]];
        $config['apps']['platform']['node_health'] = ['load_balancer' => NodeHealthFixtures::Alb];
        $config['apps']['shop']['node_health'] = ['load_balancer' => IsolationFixtures::ShopLoadBalancer];

        return $config;
    }

    /**
     * twoApps() with a hosting app (ops.aws.hosting_app) and a settings
     * secret on each app, so a test can prove the other app's is never
     * touched.
     *
     * @return array{region: string, hosting_app: string, apps: array<string, array<string, mixed>>}
     */
    public static function hosted(string $hosting = 'platform'): array
    {
        $config = self::twoApps();
        $config['apps']['platform']['secrets'] = [
            'settings' => ['label' => 'Platform settings', 'secret' => 'rhoaws/platform-settings', 'restart_service' => 'platform', 'note' => null],
        ];
        $config['apps']['shop']['secrets'] = [
            'settings' => ['label' => 'Shop settings', 'secret' => 'shop/settings', 'restart_service' => 'web', 'note' => null],
        ];

        return ['region' => $config['region'], 'hosting_app' => $hosting, 'apps' => $config['apps']];
    }
}
