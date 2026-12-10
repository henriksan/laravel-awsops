<?php

declare(strict_types=1);

namespace LaravelAwsOps\Secrets;

use LaravelAwsOps\Actions\NodeActions;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Aws\SecretValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * Reads one of the hosting app's settings secrets (its current version)
 * through the hosting app's write layer (AwsResolver::hostingOperations).
 * Only ManagedSecret instances can be read, so a secret outside the
 * hosting app's configuration is never asked for. Nothing here logs,
 * caches or returns the values: they stay inside SecretSettings.
 */
final class SecretsRead
{
    public function __construct(private readonly AwsResolver $resolver) {}

    /**
     * @return ReadOutcome data: SecretSettings (empty when the secret has
     *                     no value yet); unavailable when its value is not a
     *                     flat JSON object, or no hosting app is configured
     */
    public function read(ManagedSecret $secret): ReadOutcome
    {
        $operations = $this->resolver->hostingOperations();

        if ($operations === null) {
            return ReadOutcome::unavailable(NodeActions::NoHostingApp);
        }

        $outcome = $operations->secretValue($secret->secretId);

        if (! $outcome->isOk()) {
            return $outcome;
        }

        if (! $outcome->data instanceof SecretValue) {
            return ReadOutcome::ok(SecretSettings::empty());
        }

        $settings = SecretSettings::fromSecretString($outcome->data->versionId, $outcome->data->createdAt, $outcome->data->secretString);

        return $settings === null
            ? ReadOutcome::unavailable("{$secret->secretId} is not one flat JSON object of KEY => value, so it cannot be edited here.")
            : ReadOutcome::ok($settings);
    }
}
