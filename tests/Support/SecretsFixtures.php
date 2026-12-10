<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use ArrayObject;
use Aws\Command;
use Aws\SecretsManager\Exception\SecretsManagerException;
use Closure;
use Throwable;

/**
 * A fake settings-secret store for the Secrets page: GetSecretValue and
 * PutSecretValue routes over SecretId => {version, string}, where each
 * PutSecretValue moves the VersionId on. The router records the requests.
 */
final class SecretsFixtures
{
    /**
     * @param  array<string, array<string, string>>  $secrets  SecretId => KEY => value
     * @return ArrayObject<string, array{version: string, string: string}>
     */
    public static function store(array $secrets): ArrayObject
    {
        /** @var ArrayObject<string, array{version: string, string: string}> $store */
        $store = new ArrayObject;

        foreach ($secrets as $id => $values) {
            $store[$id] = ['version' => 'v1-'.$id, 'string' => (string) json_encode($values, JSON_FORCE_OBJECT)];
        }

        return $store;
    }

    /**
     * @param  ArrayObject<string, array{version: string, string: string}>  $store
     * @return array{GetSecretValue: Closure(array<string, mixed>): (array<string, mixed>|Throwable), PutSecretValue: Closure(array<string, mixed>): array<string, mixed>}
     */
    public static function routes(ArrayObject $store): array
    {
        $writes = 0;

        return [
            'GetSecretValue' => function (array $args) use ($store): array|Throwable {
                $id = (string) $args['SecretId'];

                if (! isset($store[$id])) {
                    return new SecretsManagerException('not found', new Command('GetSecretValue'), ['code' => 'ResourceNotFoundException']);
                }

                return ['ARN' => 'arn:'.$id, 'Name' => $id, 'VersionId' => $store[$id]['version'], 'SecretString' => $store[$id]['string']];
            },
            'PutSecretValue' => function (array $args) use ($store, &$writes): array {
                $id = (string) $args['SecretId'];
                $version = 'v'.(++$writes + 1).'-'.$id;
                $store[$id] = ['version' => $version, 'string' => (string) $args['SecretString']];

                return ['VersionId' => $version, 'Name' => $id];
            },
        ];
    }

    /**
     * AwsAppsFixture::hosted() with two settings secrets on the hosting app
     * (platform): portal (restarts rhoaws-portal) and platform (restarts
     * rhoaws-platform, with a note).
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        $config = AwsAppsFixture::hosted();
        $config['apps']['platform']['secrets'] = [
            'portal' => ['label' => 'Portal settings', 'secret' => 'rhoaws/portal', 'restart_service' => 'portal', 'note' => null],
            'platform' => ['label' => 'Platform settings', 'secret' => 'rhoaws/platform', 'restart_service' => 'platform', 'note' => 'The platform applies the change on its next deploy too.'],
        ];

        return $config;
    }

    /** Whether any request went to Secrets Manager. */
    public static function secretsRequests(AwsRouter $router): int
    {
        return count(array_filter($router->sent, fn (array $sent): bool => $sent['endpoint'] === 'secretsmanager'));
    }
}
