<?php

declare(strict_types=1);

namespace LaravelAwsOps\Secrets;

use LaravelAwsOps\Aws\AwsAppOperations;
use LaravelAwsOps\Aws\AwsApps;

/**
 * One settings secret of the hosting app (ops.aws.hosting_app, its
 * `secrets` entry): the only secrets the console's Secrets page reads or
 * writes. Never another app's, whichever app the other pages show: this
 * reads the hosting app only, never CurrentApp. Anything that looks like
 * a database secret (…-db, rds!…, …database…) is refused even if
 * configured.
 */
final readonly class ManagedSecret
{
    /** Secret names never reachable from the console, configured or not. */
    public const string ForbiddenName = AwsAppOperations::ForbiddenSecretName;

    public function __construct(
        public string $key,
        public string $label,
        public string $secretId,
        public ?string $restartServiceKey,
        public ?string $restartServiceName,
        public ?string $note,
    ) {}

    /**
     * @return array<string, self> keyed by the short name, in configured order
     */
    public static function configured(AwsApps $apps): array
    {
        $app = $apps->hostingApp();

        if ($app === null) {
            return [];
        }

        $secrets = [];

        foreach ($app->secrets as $key => $secret) {
            $secretId = $secret['secret'];

            if ($secretId === '' || preg_match(self::ForbiddenName, $secretId) === 1) {
                continue;
            }

            $restartKey = $secret['restart_service'] ?? null;

            $secrets[(string) $key] = new self(
                (string) $key,
                $secret['label'] !== '' ? $secret['label'] : (string) $key,
                $secretId,
                $restartKey,
                $restartKey === null ? null : ($app->services[$restartKey]['service'] ?? null),
                $secret['note'] ?? null,
            );
        }

        return $secrets;
    }

    public static function find(AwsApps $apps, string $key): ?self
    {
        return self::configured($apps)[$key] ?? null;
    }

    /** The ECS service name a restart applies the change to, or null when the secret names none. */
    public function restartServiceName(): ?string
    {
        return $this->restartServiceName;
    }
}
