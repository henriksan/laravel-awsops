<?php

declare(strict_types=1);

namespace LaravelAwsOps\Support;

use Closure;
use LaravelAwsOps\Exceptions\MissingDependency;

final class Requirements
{
    public const string FilamentPackage = 'filament/filament';

    public const string AwsSdkPackage = 'aws/aws-sdk-php';

    /** @var array<string, string> package => constraint, in report order */
    public const array ConsolePackages = [
        self::FilamentPackage => '^5',
        self::AwsSdkPackage => '^3',
    ];

    public const string NightwatchPackage = 'laravel/nightwatch';

    public const string NightOwlPackage = 'nightowl/agent';

    /** @var array<string, string> package => constraint, in report order */
    public const array TelemetryPackages = [
        self::NightwatchPackage => '^1.26',
        self::NightOwlPackage => '2.4.8',
    ];

    // Class names as strings: nothing autoloads them and PHPStan sees no unknown class.
    private const string FilamentClass = 'Filament\\PanelProvider';

    private const string AwsSdkClass = 'Aws\\Sdk';

    private const string NightwatchClass = 'Laravel\\Nightwatch\\Core';

    private const string NightOwlClass = 'NightOwl\\Agent\\RecordWriter';

    public const string HorizonClass = 'Laravel\\Horizon\\Horizon';

    /** @var (Closure(): bool)|null */
    private static ?Closure $filamentProbe = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $awsSdkProbe = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $horizonProbe = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $nightwatchProbe = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $nightOwlProbe = null;

    public static function filamentInstalled(): bool
    {
        return self::$filamentProbe instanceof Closure
            ? (bool) (self::$filamentProbe)()
            : class_exists(self::FilamentClass);
    }

    public static function awsSdkInstalled(): bool
    {
        return self::$awsSdkProbe instanceof Closure
            ? (bool) (self::$awsSdkProbe)()
            : class_exists(self::AwsSdkClass);
    }

    /**
     * Laravel Horizon is optional: the console wires it in only when it is
     * installed (Console\HorizonWiring). Not a console requirement.
     */
    public static function horizonInstalled(): bool
    {
        return self::$horizonProbe instanceof Closure
            ? (bool) (self::$horizonProbe)()
            : class_exists(self::HorizonClass);
    }

    /**
     * Telemetry needs Laravel Nightwatch (the recorder). The class string is
     * only checked, never instantiated.
     */
    public static function nightwatchInstalled(): bool
    {
        return self::$nightwatchProbe instanceof Closure
            ? (bool) (self::$nightwatchProbe)()
            : class_exists(self::NightwatchClass);
    }

    /**
     * Telemetry needs the NightOwl writer (the database side).
     */
    public static function nightOwlInstalled(): bool
    {
        return self::$nightOwlProbe instanceof Closure
            ? (bool) (self::$nightOwlProbe)()
            : class_exists(self::NightOwlClass);
    }

    /**
     * @internal Tests only.
     *
     * @param  (Closure(): bool)|null  $probe
     */
    public static function detectNightwatchUsing(?Closure $probe): void
    {
        self::$nightwatchProbe = $probe;
    }

    /**
     * @internal Tests only.
     *
     * @param  (Closure(): bool)|null  $probe
     */
    public static function detectNightOwlUsing(?Closure $probe): void
    {
        self::$nightOwlProbe = $probe;
    }

    /**
     * @return array<string, string> the missing telemetry packages => constraint, Nightwatch first
     */
    public static function missingForTelemetry(): array
    {
        $installed = [
            self::NightwatchPackage => self::nightwatchInstalled(),
            self::NightOwlPackage => self::nightOwlInstalled(),
        ];

        $missing = [];

        foreach (self::TelemetryPackages as $package => $constraint) {
            if (! $installed[$package]) {
                $missing[$package] = $constraint;
            }
        }

        return $missing;
    }

    /**
     * @internal Tests only.
     *
     * @param  (Closure(): bool)|null  $probe
     */
    public static function detectHorizonUsing(?Closure $probe): void
    {
        self::$horizonProbe = $probe;
    }

    /**
     * @internal Tests only.
     *
     * @param  (Closure(): bool)|null  $probe
     */
    public static function detectFilamentUsing(?Closure $probe): void
    {
        self::$filamentProbe = $probe;
    }

    /**
     * @internal Tests only.
     *
     * @param  (Closure(): bool)|null  $probe
     */
    public static function detectAwsSdkUsing(?Closure $probe): void
    {
        self::$awsSdkProbe = $probe;
    }

    /**
     * @return array<string, string> the missing console packages => constraint, Filament first
     */
    public static function missingForConsole(): array
    {
        $installed = [
            self::FilamentPackage => self::filamentInstalled(),
            self::AwsSdkPackage => self::awsSdkInstalled(),
        ];

        $missing = [];

        foreach (self::ConsolePackages as $package => $constraint) {
            if (! $installed[$package]) {
                $missing[$package] = $constraint;
            }
        }

        return $missing;
    }

    /**
     * @throws MissingDependency
     */
    public static function ensureConsoleCanBoot(): void
    {
        $missing = self::missingForConsole();

        if ($missing !== []) {
            throw MissingDependency::forConsole($missing);
        }
    }
}
