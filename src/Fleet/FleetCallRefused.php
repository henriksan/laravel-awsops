<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use RuntimeException;

/**
 * A console call to a registered app that FleetClient refused before
 * sending anything. The message names only the app key and the reason.
 */
final class FleetCallRefused extends RuntimeException
{
    public const string SelfApp = 'self';

    public const string Removed = 'removed';

    public const string Untrusted = 'untrusted';

    public const string ScopeNotGranted = 'scope not granted';

    public const string InsecureUrl = 'insecure url';

    public function __construct(public readonly string $reason, public readonly string $appKey)
    {
        parent::__construct(match ($reason) {
            self::Untrusted => "{$appKey} is untrusted: it answered with a key other than the one pinned at pairing. Calls to it are stopped; remove it and add it again to pair anew.",
            self::SelfApp => "{$appKey} is this console itself (or not a registered app); it is not called over the network.",
            self::Removed => "{$appKey} is no longer in the registry.",
            self::ScopeNotGranted => "{$appKey} is not granted this scope in the registry.",
            self::InsecureUrl => "{$appKey} has a URL that may not be called here (plain http outside the local environment, or not a valid https URL).",
            default => "The call to {$appKey} was refused ({$reason}).",
        });
    }
}
