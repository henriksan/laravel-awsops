<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

/**
 * Where an app in the fleet registry stands. Local is this console itself
 * (the "self" entry, never stored); Trusted is a paired app whose pinned key
 * still answers; Untrusted is an app that answered with another key or a
 * signature that does not verify, and is called no more until re-paired.
 */
enum AppStatus: string
{
    case Local = 'local';
    case Trusted = 'trusted';
    case Untrusted = 'untrusted';

    public function label(): string
    {
        return match ($this) {
            self::Local => 'Local',
            self::Trusted => 'Trusted',
            self::Untrusted => 'Untrusted',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Local => 'gray',
            self::Trusted => 'success',
            self::Untrusted => 'danger',
        };
    }
}
