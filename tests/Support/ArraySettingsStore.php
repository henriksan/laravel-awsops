<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use LaravelAwsOps\Contracts\SettingsStore;

/**
 * An in-memory SettingsStore: one app's settings, kept apart from the
 * test app's database store.
 */
final class ArraySettingsStore implements SettingsStore
{
    /** @var array<string, string> */
    private array $values = [];

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, #[\SensitiveParameter] string $value): void
    {
        $this->values[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->values[$key]);
    }
}
