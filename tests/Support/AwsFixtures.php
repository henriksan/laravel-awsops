<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Aws\Command;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Closure;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;

/**
 * Canned AWS SDK replies for Aws\MockHandler.
 */
final class AwsFixtures
{
    /**
     * A reply that also checks which command was sent, and with what.
     *
     * @param  array<string, mixed>  $result
     * @param  (Closure(array<string, mixed>): void)|null  $inspect
     */
    public static function expect(string $command, array $result = [], ?Closure $inspect = null): Closure
    {
        return function (CommandInterface $sent) use ($command, $result, $inspect): Result {
            expect($sent->getName())->toBe($command);

            if ($inspect !== null) {
                $inspect($sent->toArray());
            }

            return new Result($result);
        };
    }

    public static function denied(string $command, string $code = 'AccessDeniedException'): AwsException
    {
        return new AwsException("User is not authorized to perform {$command}", new Command($command), [
            'code' => $code,
            'response' => new Response(403),
        ]);
    }

    public static function error(string $command, string $code = 'ThrottlingException', int $status = 400): AwsException
    {
        return new AwsException("{$command} failed", new Command($command), [
            'code' => $code,
            'response' => new Response($status),
        ]);
    }

    /**
     * An STS AssumeRole reply for the shop app's read role.
     *
     * @return array<string, mixed>
     */
    public static function assumedRole(string $accessKeyId = 'ASIAASSUMEDEXAMPLE01', string $secret = 'assumed-secret', string $token = 'assumed-token'): array
    {
        return [
            'Credentials' => [
                'AccessKeyId' => $accessKeyId,
                'SecretAccessKey' => $secret,
                'SessionToken' => $token,
                'Expiration' => new DateTimeImmutable('+1 hour'),
            ],
            'AssumedRoleUser' => [
                'Arn' => 'arn:aws:sts::111111111111:assumed-role/shop-ops-read/laravel-awsops-shop',
                'AssumedRoleId' => 'AROAEXAMPLE:laravel-awsops-shop',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function service(string $name, int $desired, int $running, int $revision): array
    {
        return [
            'serviceName' => $name,
            'status' => 'ACTIVE',
            'desiredCount' => $desired,
            'runningCount' => $running,
            'pendingCount' => 0,
            'deployments' => [[
                'status' => 'PRIMARY',
                'taskDefinition' => "arn:aws:ecs:eu-central-1:123456789012:task-definition/{$name}:{$revision}",
                'rolloutState' => 'COMPLETED',
                'desiredCount' => $desired,
                'runningCount' => $running,
                'pendingCount' => 0,
                'failedTasks' => 0,
                'createdAt' => '2026-11-24T08:00:00Z',
                'updatedAt' => '2026-11-24T08:05:00Z',
            ]],
            'events' => [
                ['createdAt' => '2026-11-24T08:05:00Z', 'message' => "(service {$name}) has reached a steady state."],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function task(string $family, string $id, int $revision, string $container, string $digest, string $health = 'HEALTHY'): array
    {
        return [
            'taskArn' => "arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/{$id}",
            'taskDefinitionArn' => "arn:aws:ecs:eu-central-1:123456789012:task-definition/{$family}:{$revision}",
            'lastStatus' => 'RUNNING',
            'desiredStatus' => 'RUNNING',
            'healthStatus' => $health,
            'availabilityZone' => 'eu-central-1a',
            'startedAt' => '2026-11-24T08:01:00Z',
            'enableExecuteCommand' => true,
            'containers' => [[
                'name' => $container,
                'image' => "123456789012.dkr.ecr.eu-central-1.amazonaws.com/{$family}@{$digest}",
                'imageDigest' => $digest,
                'networkInterfaces' => [['privateIpv4Address' => '10.0.1.23']],
            ]],
        ];
    }
}
