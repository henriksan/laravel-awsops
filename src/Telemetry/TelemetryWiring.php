<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Nightwatch\Contracts\Ingest as IngestContract;
use Laravel\Nightwatch\Ingest as NightwatchIngest;
use Laravel\Nightwatch\RecordsBuffer;
use LaravelAwsOps\Exceptions\MissingDependency;
use LaravelAwsOps\Support\Requirements;
use NightOwl\Support\MultiIngest;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Attaches QueueIngest to Nightwatch. Nightwatch has no container binding
 * for its ingest, so the public Core::$ingest is replaced (instead) or
 * fanned out through NightOwl's MultiIngest (alongside). Runs on booting and
 * on booted; idempotent; fail-open: Core::$ingest is assigned last, so any
 * failure leaves Nightwatch as it was. Every exit binds a TelemetryState.
 */
final class TelemetryWiring
{
    /**
     * Every Ingest method QueueIngest implements. Kept here, not on
     * QueueIngest, so the compatibility check never loads that class: against
     * a Nightwatch whose interface gained a method, loading it would be fatal.
     */
    public const array IngestMethods = ['write', 'writeNow', 'ping', 'shouldDigest', 'shouldDigestWhenBufferIsFull', 'digest', 'flush'];

    private static bool $logged = false;

    public static function wire(Application $app): void
    {
        $app->instance(TelemetryState::class, self::attach($app));
    }

    /** @internal Forgets that the one-per-process message was logged (tests). */
    public static function flushState(): void
    {
        self::$logged = false;
    }

    /**
     * @param  list<string>  $methods
     */
    public static function supportsContract(array $methods): bool
    {
        return array_diff($methods, self::IngestMethods) === [];
    }

    /**
     * The methods the installed Nightwatch Ingest contract declares.
     *
     * @return list<string>
     */
    public static function contractMethods(): array
    {
        return array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(IngestContract::class))->getMethods(),
        );
    }

    /**
     * Copies the records Nightwatch's own ingest buffered before the swap,
     * and clears them there when they are moved. Guarded: only a Nightwatch
     * Ingest whose buffer can list its records is read.
     */
    public static function handOver(mixed $previous, QueueIngest $to, bool $move): void
    {
        try {
            if (! $previous instanceof NightwatchIngest) {
                return;
            }

            $buffer = $previous->buffer ?? null;
            // RecordsBuffer is @internal: list it only while it still can.
            $all = [$buffer, 'all'];

            if (! $buffer instanceof RecordsBuffer || ! is_callable($all)) {
                return;
            }

            $records = $all();

            foreach (is_array($records) ? $records : [] as $record) {
                $to->write($record);
            }

            if ($move) {
                $previous->flush();
            }
        } catch (Throwable) {
            // fail-open
        }
    }

    private static function attach(Application $app): TelemetryState
    {
        /** @var Repository $settings */
        $settings = $app->make('config');
        $config = TelemetryConfig::fromConfig($settings);

        if (! $config->enabled) {
            return new TelemetryState(false, 'Telemetry is off (OPS_TELEMETRY_ENABLED is not true).');
        }

        if (($problem = $config->problem()) !== null) {
            return self::off($problem);
        }

        $missing = Requirements::missingForTelemetry();

        if ($missing !== []) {
            return self::off(MissingDependency::forTelemetry($missing)->getMessage(), log: true);
        }

        if (! self::supportsContract(self::contractMethods())) {
            return self::off('The installed laravel/nightwatch declares Ingest methods this package does not implement; telemetry stays off.');
        }

        if ($settings->has('nightowl.enabled') && filter_var($settings->get('nightowl.enabled'), FILTER_VALIDATE_BOOL)) {
            return self::off("NightOwl's own agent ingest is on (NIGHTOWL_ENABLED): set NIGHTOWL_ENABLED=false so telemetry goes through the queue.");
        }

        if (($problem = $config->queueProblem($settings)) !== null) {
            return self::off($problem);
        }

        try {
            $core = NightwatchBridge::core($app);

            if ($core === null) {
                return self::off('Nightwatch is not active in this process.');
            }

            if (! $core->enabled()) {
                return self::off('Nightwatch is disabled (NIGHTWATCH_ENABLED).');
            }

            $ingest = $app->make(QueueIngest::class);
            $wired = new TelemetryState(
                true,
                "Telemetry goes through the queue {$config->connection}/{$config->queue} ({$config->mode->value}).",
                $config->mode,
            );

            if ($core->ingest === $ingest || ($core->ingest instanceof MultiIngest && $core->ingest->contains($ingest))) {
                return $wired;
            }

            $ingest->useQuietly(static fn (callable $callback): mixed => $core->ignore($callback));

            $previous = $core->ingest;
            $instead = $config->mode === TelemetryMode::Instead;

            self::handOver($previous, $ingest, move: $instead);

            $core->ingest = $instead ? $ingest : new MultiIngest($previous, $ingest);

            return $wired;
        } catch (Throwable $e) {
            return self::off('Telemetry could not attach to Nightwatch ('.$e::class.').', log: true);
        }
    }

    private static function off(string $reason, bool $log = false): TelemetryState
    {
        if ($log && ! self::$logged) {
            self::$logged = true;
            error_log('[laravel-awsops] '.$reason);
        }

        return new TelemetryState(false, $reason);
    }
}
