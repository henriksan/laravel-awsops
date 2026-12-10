<?php

declare(strict_types=1);

namespace LaravelAwsOps\Console;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Fleet\RegistryAwsMapping;
use LaravelAwsOps\Models\OpsApp;

/**
 * Which AWS app the console's read pages show. With no selection, or
 * 'self' selected (SelectedApp): ops.console.app when it is set, else the
 * first configured app; a set ops.console.app that names no configured
 * app shows nothing. With a paired app selected: its mapping from
 * RegistryAwsMapping (ops.aws.apps.{key}, else its registry row), else
 * nothing. Never another app in its place. Never throws: problem() says
 * what is wrong, naming config paths and app keys only, never values.
 */
final class CurrentApp
{
    public function __construct(
        private readonly Container $container,
        private readonly Repository $config,
    ) {}

    public function id(): ?string
    {
        if (! $this->isSelf()) {
            return $this->app()?->id;
        }

        $apps = $this->apps();

        if ($apps === null) {
            return null;
        }

        $chosen = $this->chosen();

        if ($chosen !== null) {
            return $apps->has($chosen) ? $chosen : null;
        }

        return $apps->ids()[0] ?? null;
    }

    public function app(): ?AwsApp
    {
        if (! $this->isSelf()) {
            $apps = $this->apps();
            $row = $this->selected()->row();

            return $apps === null || $row === null ? null : RegistryAwsMapping::awsApp($row, $apps);
        }

        $id = $this->id();
        $apps = $this->apps();

        return $id === null || $apps === null ? null : $apps->get($id);
    }

    /** Why no app is shown, or null when one is. */
    public function problem(): ?string
    {
        try {
            $apps = $this->container->make(AwsApps::class);
            // AwsApps parses eagerly and throws InvalidArgumentException on a malformed entry.
            // @phpstan-ignore catch.neverThrown
        } catch (InvalidArgumentException $e) {
            // AwsApps messages name config paths and app ids, never values.
            return 'ops.aws is not valid: '.$e->getMessage();
        }

        if (! $this->isSelf()) {
            $key = (string) $this->selected()->key();
            $row = $this->selected()->row();

            if ($row === null) {
                return "There is no app {$key}.";
            }

            if (RegistryAwsMapping::awsApp($row, $apps) === null) {
                return "No AWS mapping for {$key}: configure ops.aws.apps.{$key}, or remove the app and add it again with its cluster, services or log groups.";
            }

            return null;
        }

        if ($apps->ids() === []) {
            return 'No AWS app is configured (ops.aws.apps).';
        }

        $chosen = $this->chosen();

        if ($chosen !== null && ! $apps->has($chosen)) {
            return 'ops.console.app names no configured app.';
        }

        return null;
    }

    /** True when no paired app is selected (none, or 'self'). */
    public function isSelf(): bool
    {
        $key = $this->selected()->key();

        return $key === null || $key === OpsApp::SelfKey;
    }

    /** 'config' or 'registry' for the shown app's mapping, null for none. */
    public function mappingSource(): ?string
    {
        if ($this->isSelf()) {
            return $this->id() === null ? null : 'config';
        }

        $apps = $this->apps();
        $row = $this->selected()->row();

        return $apps === null || $row === null ? null : RegistryAwsMapping::source($row, $apps);
    }

    private function selected(): SelectedApp
    {
        return $this->container->make(SelectedApp::class);
    }

    private function chosen(): ?string
    {
        $chosen = $this->config->get('ops.console.app');

        return is_string($chosen) && $chosen !== '' ? $chosen : null;
    }

    private function apps(): ?AwsApps
    {
        try {
            return $this->container->make(AwsApps::class);
            // @phpstan-ignore catch.neverThrown
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
