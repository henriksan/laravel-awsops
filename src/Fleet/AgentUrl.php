<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

/**
 * The rules for a registered app's base URL: absolute https with a host,
 * no credentials, query or fragment, at most 255 characters. Plain http
 * is allowed only in the local environment; testing, staging and
 * production all refuse it. Checked when an app is added and again on
 * every FleetClient call.
 */
final class AgentUrl
{
    public const int MaxLength = 255;

    public static function allowsPlainHttp(): bool
    {
        return app()->environment('local');
    }

    public static function normalize(string $url): string
    {
        return rtrim(trim($url), '/');
    }

    /** What is wrong with the URL, or null when it may be called. */
    public static function problem(string $url): ?string
    {
        if ($url === '' || mb_strlen($url) > self::MaxLength) {
            return 'The app URL is required, at most 255 characters.';
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';

        if (! is_array($parts) || $host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return 'The app URL must be an absolute https URL with a host.';
        }

        if ($scheme === 'http' && ! self::allowsPlainHttp()) {
            return "Plain http is allowed only in the local environment; use the app's https URL.";
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The app URL must not contain a user or password.';
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            return 'The app URL must not have a query or fragment.';
        }

        return null;
    }
}
