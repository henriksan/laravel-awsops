<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use Aws\Credentials\CredentialProvider;
use Aws\Credentials\CredentialsInterface;
use Aws\Sts\StsClient;

/**
 * Builds each app's AWS read clients, cached per app.
 *
 * Credentials come from the SDK's default chain (on ECS, the task role)
 * unless the app names a role_arn: then the base credentials assume that
 * role through STS, once per app, memoised until they expire. Nothing here
 * reaches AWS until a client sends its first request.
 *
 * Tests pass an Aws\MockHandler (or a router) and fixed credentials, so
 * they never reach AWS.
 */
final class AwsClientFactory
{
    /** The only region the Cost Explorer API answers in. */
    public const string CostExplorerRegion = 'us-east-1';

    /** An app id of at most 40 characters keeps the session name within the 64 AWS allows. */
    public const string RoleSessionPrefix = 'laravel-awsops-';

    /**
     * What the role credentials send through STS: AssumeRole, and nothing
     * else (ReadOnlyTest).
     *
     * @var list<string>
     */
    public const array StsOperations = ['AssumeRole'];

    /** @var array<string, AwsAppClients> */
    private array $apps = [];

    /** @var array<string, AwsAppOperations> */
    private array $operations = [];

    /**
     * @param  callable|null  $handler  an Aws\MockHandler in tests; null for real HTTP
     * @param  CredentialsInterface|null  $credentials  fixed base credentials in tests; null for the SDK default chain
     */
    public function __construct(
        private readonly mixed $handler = null,
        private readonly ?CredentialsInterface $credentials = null,
        private readonly int $retries = 2,
    ) {}

    public function forApp(AwsApp $app): AwsAppClients
    {
        // Keyed by the whole mapping, not the id: a registry-built app and a
        // configured one (or two registry edits) may share an id.
        return $this->apps[$app->id.'#'.hash('xxh128', serialize($app))] ??= new AwsAppClients($app, $this->argumentsFor($app));
    }

    /**
     * The write client of the hosting app (AwsResolver::hostingOperations is
     * its only caller), cached per app. It is built from the base arguments
     * only: the console task's own credentials (the SDK's default chain),
     * never the app's role_arn, even when one is set. That role is for
     * reading another account; writes happen only in the account the
     * console runs in, with the rights its own task role grants.
     */
    public function operationsFor(AwsApp $app): AwsAppOperations
    {
        return $this->operations[$app->id] ??= new AwsAppOperations($app, $this->baseArguments());
    }

    /**
     * @return array<string, mixed>
     */
    private function argumentsFor(AwsApp $app): array
    {
        $shared = $this->baseArguments();

        if ($app->roleArn === null) {
            return $shared;
        }

        // Building the STS client sends nothing; AssumeRole runs on the first
        // signed request and is shared by all of this app's clients.
        $shared['credentials'] = CredentialProvider::memoize(CredentialProvider::assumeRole([
            'client' => new StsClient(['region' => $app->region] + $this->baseArguments()),
            'assume_role_params' => [
                'RoleArn' => $app->roleArn,
                'RoleSessionName' => self::RoleSessionPrefix.$app->id,
            ],
        ]));

        return $shared;
    }

    /**
     * The shared arguments, with the base credentials only when given: no
     * credentials key means the SDK's default chain.
     *
     * @return array<string, mixed>
     */
    private function baseArguments(): array
    {
        $arguments = [
            'version' => 'latest',
            'retries' => $this->retries,
            'http' => ['connect_timeout' => 3, 'timeout' => 15],
        ];

        if ($this->handler !== null) {
            $arguments['handler'] = $this->handler;
        }

        if ($this->credentials !== null) {
            $arguments['credentials'] = $this->credentials;
        }

        return $arguments;
    }
}
