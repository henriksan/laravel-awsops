<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use Aws\ApplicationAutoScaling\ApplicationAutoScalingClient;
use Aws\AwsClient;
use Aws\Ecs\EcsClient;
use Aws\Exception\AwsException;
use Aws\SecretsManager\SecretsManagerClient;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ScalingPolicy;
use LaravelAwsOps\Support\ReadOutcome;
use SensitiveParameter;

/**
 * The package's only AWS writes, and its only Secrets Manager client, for
 * the hosting app (ops.aws.hosting_app) alone. AwsResolver::hostingOperations
 * is the only way to get one; AwsClientFactory builds it with the console
 * task's own credentials, never with an app's role_arn.
 *
 * The callers (NodeActions, the Secrets page) check the permission, the
 * step-up and the target, and audit; this class only talks to AWS. As
 * defence in depth it still refuses any ECS service or secret that is not
 * one of the hosting app's, and any secret whose id looks like a
 * database's. ReadOnlyTest keeps every other file in src read-only and this
 * one to exactly WriteOperations.
 *
 * Each method returns a ReadOutcome through AwsRead::attempt: a refused
 * call is "not permitted", never a crash.
 */
final class AwsAppOperations
{
    /**
     * The only operations this class sends, per client. Exact on purpose,
     * so any change shows in review.
     *
     * @var array<class-string<AwsClient>, list<string>>
     */
    public const array WriteOperations = [
        EcsClient::class => ['StopTask', 'UpdateService'],
        ApplicationAutoScalingClient::class => ['RegisterScalableTarget', 'PutScalingPolicy'],
        SecretsManagerClient::class => ['GetSecretValue', 'PutSecretValue'],
    ];

    /** Secret ids never read or written here, even when configured: database credentials. */
    public const string ForbiddenSecretName = '/(^rds!|-db$|-db\/|database)/i';

    public const string UnknownService = 'Not a service of this console\'s own app.';

    public const string UnknownSecret = 'Not a settings secret of this console\'s own app.';

    /** @var array<class-string<AwsClient>, AwsClient> */
    private array $clients = [];

    /**
     * @param  array<string, mixed>  $arguments  the shared SDK client arguments, without region or role credentials
     */
    public function __construct(
        public readonly AwsApp $app,
        private readonly array $arguments,
    ) {}

    /**
     * ecs:StopTask. The service starts a replacement.
     *
     * @return ReadOutcome data: null
     */
    public function stopServiceTask(string $serviceName, string $taskId, string $reason): ReadOutcome
    {
        $cluster = $this->clusterFor($serviceName);

        if ($cluster === null) {
            return ReadOutcome::unavailable(self::UnknownService);
        }

        return AwsRead::attempt('ecs', function () use ($cluster, $taskId, $reason): null {
            $this->ecsClient()->stopTask([
                'cluster' => $cluster,
                'task' => $taskId,
                'reason' => mb_substr($reason, 0, 255),
            ]);

            return null;
        });
    }

    /**
     * ecs:UpdateService with forceNewDeployment: a rolling restart on the
     * same task definition.
     *
     * @return ReadOutcome data: null
     */
    public function forceNewDeployment(string $serviceName): ReadOutcome
    {
        $cluster = $this->clusterFor($serviceName);

        if ($cluster === null) {
            return ReadOutcome::unavailable(self::UnknownService);
        }

        return AwsRead::attempt('ecs', function () use ($cluster, $serviceName): null {
            $this->ecsClient()->updateService([
                'cluster' => $cluster,
                'service' => $serviceName,
                'forceNewDeployment' => true,
            ]);

            return null;
        });
    }

    /**
     * ecs:UpdateService with desiredCount: the task count now, until
     * autoscaling moves it again.
     *
     * @return ReadOutcome data: null
     */
    public function setDesiredCount(string $serviceName, int $desired): ReadOutcome
    {
        $cluster = $this->clusterFor($serviceName);

        if ($cluster === null) {
            return ReadOutcome::unavailable(self::UnknownService);
        }

        return AwsRead::attempt('ecs', function () use ($cluster, $serviceName, $desired): null {
            $this->ecsClient()->updateService([
                'cluster' => $cluster,
                'service' => $serviceName,
                'desiredCount' => $desired,
            ]);

            return null;
        });
    }

    /**
     * application-autoscaling:RegisterScalableTarget on the existing target:
     * new min and max, nothing else.
     *
     * @return ReadOutcome data: null
     */
    public function setCapacity(ScalableTarget $target, int $min, int $max): ReadOutcome
    {
        if (! $this->ownsTarget($target)) {
            return ReadOutcome::unavailable(self::UnknownService);
        }

        return AwsRead::attempt('application-autoscaling', function () use ($target, $min, $max): null {
            $this->autoScalingClient()->registerScalableTarget([
                'ServiceNamespace' => ScalableTarget::Namespace,
                'ResourceId' => $target->resourceId,
                'ScalableDimension' => ScalableTarget::Dimension,
                'MinCapacity' => $min,
                'MaxCapacity' => $max,
            ]);

            return null;
        });
    }

    /**
     * application-autoscaling:PutScalingPolicy on an existing target
     * tracking policy: the new target value, every other field of its
     * configuration exactly as read.
     *
     * @return ReadOutcome data: null
     */
    public function setPolicyTargetValue(ScalableTarget $target, ScalingPolicy $policy, float $value): ReadOutcome
    {
        if (! $this->ownsTarget($target)) {
            return ReadOutcome::unavailable(self::UnknownService);
        }

        return AwsRead::attempt('application-autoscaling', function () use ($target, $policy, $value): null {
            $this->autoScalingClient()->putScalingPolicy([
                'PolicyName' => $policy->name,
                'ServiceNamespace' => ScalableTarget::Namespace,
                'ResourceId' => $target->resourceId,
                'ScalableDimension' => ScalableTarget::Dimension,
                'PolicyType' => ScalingPolicy::TargetTracking,
                'TargetTrackingScalingConfiguration' => [...$policy->configuration, 'TargetValue' => $value],
            ]);

            return null;
        });
    }

    /**
     * secretsmanager:GetSecretValue of one of the hosting app's settings
     * secrets (AWSCURRENT).
     *
     * @return ReadOutcome data: SecretValue, or null when the secret does not exist
     */
    public function secretValue(string $secretId): ReadOutcome
    {
        if (! $this->ownsSecret($secretId)) {
            return ReadOutcome::unavailable(self::UnknownSecret);
        }

        return AwsRead::attempt('secretsmanager', function () use ($secretId): ?SecretValue {
            try {
                $result = $this->secretsClient()->getSecretValue(['SecretId' => $secretId]);
            } catch (AwsException $exception) {
                if ($exception->getAwsErrorCode() === 'ResourceNotFoundException') {
                    return null;
                }

                throw $exception;
            }

            $created = $result['CreatedDate'] ?? null;

            return new SecretValue(
                is_string($result['VersionId'] ?? null) ? $result['VersionId'] : null,
                $created instanceof DateTimeInterface ? CarbonImmutable::instance($created) : null,
                is_string($result['SecretString'] ?? null) ? $result['SecretString'] : '',
            );
        });
    }

    /**
     * secretsmanager:PutSecretValue: a new AWSCURRENT version of one of the
     * hosting app's settings secrets. The value never reaches a log: it is a
     * sensitive parameter and AwsRead logs only the operation and code.
     *
     * @return ReadOutcome data: string|null the new VersionId
     */
    public function writeSecret(string $secretId, #[SensitiveParameter] string $secretString): ReadOutcome
    {
        if (! $this->ownsSecret($secretId)) {
            return ReadOutcome::unavailable(self::UnknownSecret);
        }

        return AwsRead::attempt('secretsmanager', function () use ($secretId, $secretString): ?string {
            $result = $this->secretsClient()->putSecretValue([
                'SecretId' => $secretId,
                'SecretString' => $secretString,
            ]);

            return is_string($result['VersionId'] ?? null) ? $result['VersionId'] : null;
        });
    }

    /** The app's cluster when $serviceName is one of its services, else null. */
    private function clusterFor(string $serviceName): ?string
    {
        if ($this->app->cluster === null) {
            return null;
        }

        foreach ($this->app->services as $service) {
            if ($service['service'] === $serviceName) {
                return $this->app->cluster;
            }
        }

        return null;
    }

    private function ownsTarget(ScalableTarget $target): bool
    {
        if ($this->app->cluster === null) {
            return false;
        }

        foreach ($this->app->services as $service) {
            if ($target->resourceId === ScalableTarget::resourceId($this->app->cluster, $service['service'])) {
                return true;
            }
        }

        return false;
    }

    private function ownsSecret(string $secretId): bool
    {
        if (preg_match(self::ForbiddenSecretName, $secretId) === 1) {
            return false;
        }

        foreach ($this->app->secrets as $secret) {
            if ($secret['secret'] === $secretId) {
                return true;
            }
        }

        return false;
    }

    private function ecsClient(): EcsClient
    {
        return $this->client(EcsClient::class);
    }

    private function autoScalingClient(): ApplicationAutoScalingClient
    {
        return $this->client(ApplicationAutoScalingClient::class);
    }

    private function secretsClient(): SecretsManagerClient
    {
        return $this->client(SecretsManagerClient::class);
    }

    /**
     * @template T of AwsClient
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function client(string $class): AwsClient
    {
        /** @var T */
        return $this->clients[$class] ??= new $class(['region' => $this->app->region] + $this->arguments);
    }
}
