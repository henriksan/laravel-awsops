<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use RuntimeException;

/**
 * The service providers a console host gets from package discovery:
 * filament/filament and everything it requires, transitively, read from
 * vendor/composer/installed.json. Testbench does not discover packages, so
 * TestCase registers these itself, only with the console role on.
 */
final class ConsoleProviders
{
    public const string Root = 'filament/filament';

    /** Never registered: Fortify's provider adds login routes of its own. */
    public const array Excluded = ['laravel/fortify'];

    /** @var list<class-string>|null */
    private static ?array $discovered = null;

    /**
     * Providers in dependency order: a package's dependencies come before it.
     *
     * @return list<class-string>
     */
    public static function discovered(): array
    {
        return self::$discovered ??= self::discover();
    }

    /**
     * @return list<class-string>
     */
    private static function discover(): array
    {
        $packages = self::installedPackages();
        $dontDiscover = self::dontDiscover($packages);

        if (in_array('*', $dontDiscover, true)) {
            return [];
        }

        $ordered = [];
        $visiting = [];
        self::visit(self::Root, $packages, $ordered, $visiting);

        $providers = [];

        foreach ($ordered as $name) {
            if (in_array($name, self::Excluded, true) || in_array($name, $dontDiscover, true)) {
                continue;
            }

            foreach ((array) ($packages[$name]['extra']['laravel']['providers'] ?? []) as $provider) {
                if (is_string($provider) && ! in_array($provider, $providers, true)) {
                    /** @var class-string $provider */
                    $providers[] = $provider;
                }
            }
        }

        return $providers;
    }

    /**
     * Depth-first, dependencies first. Names that are not installed packages
     * (php, ext-*, components a package replaces) are skipped.
     *
     * @param  array<string, array<string, mixed>>  $packages
     * @param  list<string>  $ordered
     * @param  array<string, true>  $visiting
     */
    private static function visit(string $name, array $packages, array &$ordered, array &$visiting): void
    {
        if (! isset($packages[$name]) || isset($visiting[$name]) || in_array($name, $ordered, true)) {
            return;
        }

        $visiting[$name] = true;

        foreach (array_keys((array) ($packages[$name]['require'] ?? [])) as $dependency) {
            self::visit((string) $dependency, $packages, $ordered, $visiting);
        }

        $ordered[] = $name;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function installedPackages(): array
    {
        $path = PackageFiles::path('vendor/composer/installed.json');

        if (! is_file($path)) {
            throw new RuntimeException('vendor/composer/installed.json not found: run composer install.');
        }

        /** @var array<string, mixed> $installed */
        $installed = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $packages = [];

        foreach ((array) ($installed['packages'] ?? $installed) as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $packages[$package['name']] = $package;
            }
        }

        return $packages;
    }

    /**
     * The root manifest's dont-discover plus every installed package's.
     *
     * @param  array<string, array<string, mixed>>  $packages
     * @return list<string>
     */
    private static function dontDiscover(array $packages): array
    {
        $names = (array) (PackageFiles::composer()['extra']['laravel']['dont-discover'] ?? []);

        foreach ($packages as $package) {
            $names = [...$names, ...(array) ($package['extra']['laravel']['dont-discover'] ?? [])];
        }

        return array_values(array_filter($names, 'is_string'));
    }
}
