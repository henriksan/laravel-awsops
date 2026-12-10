<?php

declare(strict_types=1);

namespace LaravelAwsOps\Integrations;

use LaravelAwsOps\Contracts\Integrations;

/**
 * The default: the host app adds no console link and no help links.
 */
final class NullIntegrations implements Integrations
{
    public function registerConsoleLink(string $consoleUrl): void {}

    public function helpUrl(string $page): ?string
    {
        return null;
    }
}
