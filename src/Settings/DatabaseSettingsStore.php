<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

use InvalidArgumentException;
use LaravelAwsOps\Contracts\SettingsStore;

/**
 * Stores settings in the ops settings table, encrypted with the app key.
 *
 * After rotating APP_KEY, list the old keys in APP_PREVIOUS_KEYS. Otherwise
 * get() throws a DecryptException, on purpose: a secret that cannot be read
 * must never look like a missing one.
 *
 * Keys are lower case so that a case-insensitive column collation (MySQL's
 * default) cannot make two keys share a row.
 */
final class DatabaseSettingsStore implements SettingsStore
{
    public const string KeyPattern = '/^[a-z0-9][a-z0-9._:-]{0,190}\z/';

    public function get(string $key): ?string
    {
        $this->assertValidKey($key);

        return Setting::query()->where('key', $key)->first()?->value;
    }

    public function set(string $key, #[\SensitiveParameter] string $value): void
    {
        $this->assertValidKey($key);

        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public function forget(string $key): void
    {
        $this->assertValidKey($key);

        Setting::query()->where('key', $key)->delete();
    }

    private function assertValidKey(string $key): void
    {
        if (preg_match(self::KeyPattern, $key) !== 1) {
            throw new InvalidArgumentException('Ops setting keys are 1–191 characters: lower-case letters, digits, ". _ : -", starting with a letter or digit.');
        }
    }
}
