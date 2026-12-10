<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Contracts\Container\Container;
use Laravel\Nightwatch\Core;
use Throwable;

/**
 * The few Nightwatch calls telemetry needs, by class string so nothing is
 * loaded when Nightwatch is absent. Fail-open.
 */
final class NightwatchBridge
{
    public const string CoreClass = 'Laravel\\Nightwatch\\Core';

    /**
     * @return Core<*>|null
     */
    public static function core(Container $app): ?object
    {
        if (! $app->bound(self::CoreClass)) {
            return null;
        }

        return $app->make(self::CoreClass);
    }

    /** Leaves the current execution unsampled, so it is never recorded. */
    public static function dontSample(Container $app): void
    {
        try {
            self::core($app)?->dontSample();
        } catch (Throwable) {
            // fail-open
        }
    }

    /**
     * Runs the callback with Nightwatch recording paused, or directly when
     * there is no Nightwatch.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function ignore(Container $app, callable $callback): mixed
    {
        $core = null;

        try {
            $core = self::core($app);
        } catch (Throwable) {
            // fail-open: run without pausing
        }

        return $core !== null ? $core->ignore($callback) : $callback();
    }
}
