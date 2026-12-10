<?php

declare(strict_types=1);

namespace LaravelAwsOps\Exceptions;

use RuntimeException;

final class MissingDependency extends RuntimeException
{
    /**
     * @param  non-empty-array<string, string>  $missing  package => constraint
     */
    public static function forConsole(array $missing): self
    {
        [$list, $require] = self::describe($missing);

        return new self(
            "The ops console is on (OPS_CONSOLE_ENABLED) but needs {$list}: run \"composer require {$require}\", or turn the console off."
        );
    }

    /**
     * Never thrown at boot: telemetry being unavailable must not break the
     * host. The message is reported by the telemetry status instead.
     *
     * @param  non-empty-array<string, string>  $missing  package => constraint
     */
    public static function forTelemetry(array $missing): self
    {
        [$list, $require] = self::describe($missing);

        return new self(
            "Telemetry is on (OPS_TELEMETRY_ENABLED) but needs {$list}: add the VCS repository https://github.com/henriksan/nightowl-agent to your composer.json and run \"composer require {$require}\", or turn telemetry off."
        );
    }

    /**
     * @param  non-empty-array<string, string>  $missing
     * @return array{0: string, 1: string} the human list and the composer require arguments
     */
    private static function describe(array $missing): array
    {
        $named = [];
        $required = [];

        foreach ($missing as $package => $constraint) {
            $named[] = "{$package} {$constraint}";
            $required[] = "{$package}:{$constraint}";
        }

        $last = array_pop($named);
        $list = $named === [] ? $last : implode(', ', $named).' and '.$last;

        return [$list, implode(' ', $required)];
    }
}
