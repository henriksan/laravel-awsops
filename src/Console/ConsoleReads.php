<?php

declare(strict_types=1);

namespace LaravelAwsOps\Console;

use Closure;
use LaravelAwsOps\Alarms\CloudWatchAlarms;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Cache\ValkeyStatus;
use LaravelAwsOps\Costs\CostExplorer;
use LaravelAwsOps\Costs\MonthlyCosts;
use LaravelAwsOps\Database\AuroraStatus;
use LaravelAwsOps\Ecs\EcsInventory;
use LaravelAwsOps\Ecs\NodeHealth;
use LaravelAwsOps\Ecs\NodeHistory;
use LaravelAwsOps\Ecs\ServiceScaling;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Logs\LogsInsights;
use LaravelAwsOps\Queues\QueueDepths;

/**
 * The read pages' collectors, all on the current app's clients (CurrentApp).
 * Each factory answers null when no app is shown. Bound once per request;
 * tests rebind it with a sleep that does not wait.
 */
final class ConsoleReads
{
    private ?AwsAppClients $clients = null;

    /**
     * @param  (Closure(int): void)|null  $sleep  for the collectors that poll
     */
    public function __construct(
        private readonly CurrentApp $current,
        private readonly AwsResolver $resolver,
        private readonly ?Closure $sleep = null,
    ) {}

    public function clients(): ?AwsAppClients
    {
        $app = $this->current->app();

        if ($app === null) {
            return null;
        }

        if ($this->clients === null || $this->clients->app != $app) {
            $this->clients = $this->resolver->forAwsApp($app);
        }

        return $this->clients;
    }

    public function inventory(): ?EcsInventory
    {
        $clients = $this->clients();

        return $clients === null ? null : new EcsInventory($clients);
    }

    public function nodeHealth(): ?NodeHealth
    {
        $clients = $this->clients();

        return $clients === null ? null : new NodeHealth($clients, $this->sleep);
    }

    public function nodeHistory(): ?NodeHistory
    {
        $clients = $this->clients();

        return $clients === null ? null : new NodeHistory($clients);
    }

    public function scaling(): ?ServiceScaling
    {
        $clients = $this->clients();

        return $clients === null ? null : new ServiceScaling($clients);
    }

    public function insights(): ?LogsInsights
    {
        $clients = $this->clients();

        return $clients === null ? null : new LogsInsights($clients, new LogRedactor, $this->sleep);
    }

    public function liveTail(): ?LiveTail
    {
        $clients = $this->clients();

        return $clients === null ? null : new LiveTail($clients, new LogRedactor);
    }

    public function alarms(): ?CloudWatchAlarms
    {
        $clients = $this->clients();

        return $clients === null ? null : new CloudWatchAlarms($clients);
    }

    public function costs(): ?MonthlyCosts
    {
        $clients = $this->clients();

        return $clients === null ? null : new MonthlyCosts(new CostExplorer($clients));
    }

    public function valkey(): ?ValkeyStatus
    {
        $clients = $this->clients();

        return $clients === null ? null : new ValkeyStatus($clients);
    }

    public function aurora(): ?AuroraStatus
    {
        $clients = $this->clients();

        return $clients === null ? null : new AuroraStatus($clients);
    }

    public function queueDepths(): ?QueueDepths
    {
        $app = $this->current->app();

        return $app === null ? null : new QueueDepths($app);
    }
}
