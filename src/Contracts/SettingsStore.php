<?php

declare(strict_types=1);

namespace LaravelAwsOps\Contracts;

/**
 * Key/value storage for package settings and secrets, encrypted at rest by
 * the default implementation.
 *
 * Values are strings. Callers holding binary data should base64-encode it
 * first; raw bytes also round-trip through the default implementation.
 */
interface SettingsStore
{
    /** The stored value, or null when the key is not set. */
    public function get(string $key): ?string;

    /** Stores the value, replacing any previous value for the key. */
    public function set(string $key, #[\SensitiveParameter] string $value): void;

    /** Removes the key; does nothing when it is not set. */
    public function forget(string $key): void;
}
