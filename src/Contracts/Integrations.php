<?php

declare(strict_types=1);

namespace LaravelAwsOps\Contracts;

/**
 * Hooks into the host app's own UI. The default implementation does nothing.
 */
interface Integrations
{
    /** Called once the console is booted, with its URL, so the host can link to it from its own admin menu. */
    public function registerConsoleLink(string $consoleUrl): void;

    /** A help link for a console page, or null. */
    public function helpUrl(string $page): ?string;
}
