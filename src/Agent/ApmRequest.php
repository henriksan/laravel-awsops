<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Apm\IssuesRead;

/**
 * The parameters of an APM request, checked against this app's own config
 * before anything is read. Every value is allow-listed or bounded; anything
 * else throws ApmRequestRefused with a fixed message that never echoes
 * input.
 */
final class ApmRequest
{
    public const int MaxQueryLength = 512;

    public const int MaxValueLength = 128;

    public const string LimitPattern = '/\A[1-9][0-9]{0,3}\z/';

    /**
     * The query's parameters, each a single string of 1 to MaxValueLength
     * characters, and only the allowed names.
     *
     * @param  array<mixed>  $query
     * @param  list<string>  $allowed
     * @return array<string, string>
     */
    public static function parameters(array $query, array $allowed): array
    {
        if (strlen(http_build_query($query)) > self::MaxQueryLength) {
            throw new ApmRequestRefused('The query string is too long.');
        }

        foreach (array_keys($query) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new ApmRequestRefused($allowed === []
                    ? 'This endpoint takes no parameters.'
                    : 'This endpoint takes only: '.implode(', ', $allowed).'.');
            }
        }

        $parameters = [];

        foreach ($query as $key => $value) {
            if (! is_string($value) || $value === '' || mb_strlen($value) > self::MaxValueLength) {
                throw new ApmRequestRefused('Each parameter must be a single value of 1 to '.self::MaxValueLength.' characters.');
            }

            $parameters[(string) $key] = $value;
        }

        return $parameters;
    }

    /** @param  array<string, string>  $p */
    public static function scope(array $p): ApmScope
    {
        $environment = self::environment($p);
        $range = ApmRange::Day;

        if (array_key_exists('range', $p)) {
            $range = ApmRange::tryFrom($p['range'])
                ?? throw new ApmRequestRefused('Not a range: use '.self::either(array_map(static fn (ApmRange $range): string => $range->value, ApmRange::cases())).'.');
        }

        return new ApmScope($environment, $range);
    }

    /** @param  array<string, string>  $p */
    public static function environment(array $p): string
    {
        $environments = ApmScope::environments();

        if (! array_key_exists('environment', $p)) {
            return $environments[0];
        }

        if (! in_array($p['environment'], $environments, true)) {
            throw new ApmRequestRefused('Not an APM environment of this app.');
        }

        return $p['environment'];
    }

    /** @param  array<string, string>  $p */
    public static function limit(array $p, int $max): int
    {
        if (! array_key_exists('limit', $p)) {
            return $max;
        }

        if (preg_match(self::LimitPattern, $p['limit']) !== 1 || (int) $p['limit'] > $max) {
            throw new ApmRequestRefused("The limit must be a whole number from 1 to {$max}.");
        }

        return (int) $p['limit'];
    }

    /** @param  array<string, string>  $p */
    public static function status(array $p): ?string
    {
        if (! array_key_exists('status', $p) || $p['status'] === 'all') {
            return null;
        }

        if (in_array($p['status'], IssuesRead::STATUSES, true)) {
            return $p['status'];
        }

        throw new ApmRequestRefused('Not an issue status: use open, resolved, ignored or all.');
    }

    /** @param  array<string, string>  $p */
    public static function breakdown(array $p): Breakdown
    {
        $breakdown = array_key_exists('type', $p) ? Breakdown::forType($p['type']) : null;

        return $breakdown ?? throw new ApmRequestRefused('Not a breakdown: use '.self::either(Breakdown::Types).'.');
    }

    /** @param  list<string>  $names  "a, b or c" */
    private static function either(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' or '.$last;
    }
}
