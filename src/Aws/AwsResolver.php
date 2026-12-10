<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use LaravelAwsOps\Exceptions\UnknownAwsApp;

/**
 * Collectors take the AwsAppClients this returns: `->app` is their
 * configuration and the accessors are their clients.
 */
final class AwsResolver
{
    public function __construct(
        private readonly AwsApps $apps,
        private readonly AwsClientFactory $factory,
    ) {}

    /**
     * @throws UnknownAwsApp
     */
    public function forApp(string $id): AwsAppClients
    {
        return $this->factory->forApp($this->apps->get($id));
    }

    /**
     * The read clients of an already-resolved mapping (the selected app's,
     * CurrentApp::app()). Read-only: writes use only the hosting app's write client.
     */
    public function forAwsApp(AwsApp $app): AwsAppClients
    {
        return $this->factory->forApp($app);
    }

    /**
     * The write client of the hosting app (ops.aws.hosting_app), or null
     * when none is configured. Takes no app id on purpose: no caller can
     * point a write at another app.
     */
    public function hostingOperations(): ?AwsAppOperations
    {
        $app = $this->apps->hostingApp();

        return $app === null ? null : $this->factory->operationsFor($app);
    }

    /** The hosting app's read clients (for the checks before a write), or null when none is configured. */
    public function hostingClients(): ?AwsAppClients
    {
        $app = $this->apps->hostingApp();

        return $app === null ? null : $this->factory->forApp($app);
    }
}
