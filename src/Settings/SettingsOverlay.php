<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use LaravelAwsOps\Telemetry\NightwatchBridge;
use Throwable;

/**
 * Lays the Settings page's stored values (OpsSettings) over the config
 * repository: once while the app boots, and at the start of every HTTP
 * request, queued job and console command, so a change reaches every
 * process within CheckSeconds, Octane workers included.
 *
 * Cheap on the hot path: the stored values are kept per process; the
 * version stamp in the shared cache is read at most every CheckSeconds,
 * and the SettingsStore only when that stamp changed. Without stored values
 * nothing is set. A value removed from the page goes back to the config
 * value it replaced (kept the first time it was replaced). Fail-open: a
 * store or cache that cannot be read leaves the config as it is.
 */
final class SettingsOverlay
{
    public const int CheckSeconds = 10;

    public const string VersionKey = 'ops:settings:version';

    /** @var array<string, mixed> config key => stored value */
    private static array $values = [];

    /** @var array<string, array{0: mixed}> config key => the config value it replaced */
    private static array $originals = [];

    private static ?string $version = null;

    private static bool $loaded = false;

    /** This process stored a change: read it at the next apply(). */
    private static bool $forced = false;

    private static float $checkedAt = 0.0;

    /** Bumped whenever this process's values change (QueueIngest rebuilds its sampler then). */
    private static int $generation = 0;

    public static function apply(Container $app): void
    {
        try {
            $now = microtime(true);

            // A failed read is retried at the next check too, never on every call.
            if (self::$forced || self::$checkedAt === 0.0 || $now - self::$checkedAt >= self::CheckSeconds) {
                self::$checkedAt = $now;
                self::$forced = false;
                // Not recorded by Nightwatch: the host's telemetry shows its own work only.
                NightwatchBridge::ignore($app, static fn () => self::refresh($app));
            }

            if (self::$values === [] && self::$originals === []) {
                return;
            }

            /** @var Repository $config */
            $config = $app->make('config');

            foreach (self::$values as $key => $value) {
                if (! array_key_exists($key, self::$originals)) {
                    self::$originals[$key] = [$config->get($key)];
                }

                $config->set($key, $value);
            }

            foreach (self::$originals as $key => [$original]) {
                if (! array_key_exists($key, self::$values)) {
                    $config->set($key, $original);
                }
            }
        } catch (Throwable) {
            // fail-open: the config stays as it is
        }
    }

    /** This process's values changed this many times. */
    public static function generation(): int
    {
        return self::$generation;
    }

    /** The page stored a change: every process re-reads it at its next check, this one at once. */
    public static function changed(): void
    {
        self::$loaded = false;
        self::$forced = true;

        try {
            self::cache(app())->forever(self::VersionKey, bin2hex(random_bytes(8)));
        } catch (Throwable) {
            // the other processes pick it up when their cache works again
        }
    }

    /** The next apply() checks the version stamp at once (tests). */
    public static function expireCheck(): void
    {
        self::$checkedAt = 0.0;
    }

    /** Forgets everything this process knows (tests). */
    public static function flush(): void
    {
        self::$values = [];
        self::$originals = [];
        self::$version = null;
        self::$loaded = false;
        self::$forced = false;
        self::$checkedAt = 0.0;
    }

    private static function refresh(Container $app): void
    {
        try {
            $version = self::cache($app)->get(self::VersionKey);
            $version = is_string($version) ? $version : '';
        } catch (Throwable) {
            // No shared stamp: read the store at every check instead.
            $version = null;
        }

        if (self::$loaded && $version !== null && $version === self::$version) {
            return;
        }

        $values = $app->make(OpsSettings::class)->read();

        if ($values === null) {
            return;
        }

        self::$version = $version;
        self::$loaded = true;

        if ($values !== self::$values) {
            self::$values = $values;
            self::$generation++;
        }
    }

    private static function cache(Container $app): \Illuminate\Contracts\Cache\Repository
    {
        $store = $app->make('config')->get('ops.settings.cache_store');

        return $app->make(CacheFactory::class)->store(is_string($store) && $store !== '' ? $store : null);
    }
}
