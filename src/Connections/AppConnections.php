<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use Illuminate\Contracts\Container\Container;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Fleet\FleetClient;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use Throwable;

/**
 * The connection to an app by registry key: 'self' is this console's own
 * app (in-process), a registry row is a paired app (over its agent API),
 * a key reserved by the console's URLs or anything else is none.
 */
final class AppConnections
{
    public function __construct(private readonly Container $container) {}

    public function local(): AppConnection
    {
        return $this->container->make(LocalConnection::class);
    }

    public function for(string $key): ?AppConnection
    {
        if ($key === OpsApp::SelfKey) {
            return $this->local();
        }

        if (in_array($key, OpsApp::RouteReservedKeys, true)) {
            // Even a row inserted directly with such a key is never an app.
            return null;
        }

        try {
            $row = OpsApp::query()->where('key', $key)->first();
        } catch (Throwable) {
            // No registry table (yet): no paired apps.
            return null;
        }

        if (! $row instanceof OpsApp) {
            return null;
        }

        return new RemoteConnection(
            $row,
            $this->container->make(FleetClient::class),
            $this->container->make(AgentClient::class),
            $this->container->make(CircuitBreaker::class),
        );
    }

    /** The selected app's connection (SelectedApp); this console's when none is selected. */
    public function selected(): ?AppConnection
    {
        return $this->for($this->container->make(SelectedApp::class)->key() ?? OpsApp::SelfKey);
    }
}
