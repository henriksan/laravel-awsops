<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Closure;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Signing\KeyPair;

/**
 * The console keys paired with this agent, kept as JSON in the
 * SettingsStore (encrypted at rest by the default store, and shared by
 * every instance through the database). Writes run under a cache lock on
 * ops.agent.cache_store, so a concurrent unpair and rotation cannot lose
 * an update and bring back a removed key. Reads never log a value.
 */
final class PairedConsoles
{
    public const string SettingKey = 'agent.paired_consoles';

    public const string LockKey = 'ops-agent:paired-consoles';

    private const int LabelMaxLength = 100;

    private const int OperatorMaxLength = 255;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Factory $cache,
    ) {}

    /**
     * Every valid paired key, in stored order; the first entry wins for a
     * duplicate key id. Exceptions from the store propagate.
     *
     * @return list<PairedConsole>
     */
    public function all(): array
    {
        return array_values($this->read());
    }

    public function find(string $keyId): ?PairedConsole
    {
        return $this->read()[$keyId] ?? null;
    }

    /** Pair a key, or refresh the entry that already holds it. */
    public function add(string $publicKey, ?string $label, ?string $operator, ?string $replaces = null): PairedConsole
    {
        $console = new PairedConsole(
            KeyPair::fingerprint($publicKey),
            $publicKey,
            self::label($label),
            $operator === null ? null : mb_substr($operator, 0, self::OperatorMaxLength),
            now()->toImmutable(),
            $replaces,
        );

        $this->write(static function (array $consoles) use ($console): array {
            $consoles[$console->keyId] = $console;

            return $consoles;
        });

        return $console;
    }

    /**
     * Remove a key, its successor and the key it replaces.
     *
     * @return list<string> the removed key ids, sorted
     */
    public function remove(string $keyId): array
    {
        $removed = [];

        $this->write(static function (array $consoles) use ($keyId, &$removed): array {
            $target = $consoles[$keyId] ?? null;

            foreach ($consoles as $id => $console) {
                if ($id === $keyId || $console->replaces === $keyId || ($target !== null && $id === $target->replaces)) {
                    $removed[] = $id;
                    unset($consoles[$id]);
                }
            }

            return $consoles;
        });

        sort($removed);

        return $removed;
    }

    /**
     * Drop the key a successor replaces and clear the successor's link.
     *
     * @return string|null the retired key id, or null when there was none
     */
    public function retire(string $successorKeyId): ?string
    {
        $retired = null;

        $this->write(static function (array $consoles) use ($successorKeyId, &$retired): array {
            $successor = $consoles[$successorKeyId] ?? null;

            if ($successor === null || $successor->replaces === null) {
                return $consoles;
            }

            if (isset($consoles[$successor->replaces])) {
                $retired = $successor->replaces;
                unset($consoles[$successor->replaces]);
            }

            $consoles[$successorKeyId] = new PairedConsole(
                $successor->keyId,
                $successor->publicKey,
                $successor->label,
                $successor->operator,
                $successor->pairedAt,
                null,
            );

            return $consoles;
        });

        return $retired;
    }

    /**
     * @return array<string, PairedConsole> by key id
     */
    private function read(): array
    {
        $value = $this->settings->get(self::SettingKey);

        if ($value === null) {
            return [];
        }

        $decoded = json_decode($value, true);

        if (! is_array($decoded) || ! is_array($decoded['consoles'] ?? null) || ! array_is_list($decoded['consoles'])) {
            Log::warning('The setting agent.paired_consoles is not valid; no paired console key is trusted.');

            return [];
        }

        $consoles = [];

        foreach ($decoded['consoles'] as $index => $entry) {
            $console = PairedConsole::fromArray($entry);

            if ($console === null) {
                Log::warning("The setting agent.paired_consoles entry {$index} is not a valid console key; it is ignored.");

                continue;
            }

            $consoles[$console->keyId] ??= $console;
        }

        return $consoles;
    }

    /**
     * Read, modify and save under the lock when the store has locks.
     *
     * @param  Closure(array<string, PairedConsole>): array<string, PairedConsole>  $change
     */
    private function write(Closure $change): void
    {
        $apply = function () use ($change): void {
            $consoles = $change($this->read());

            if ($consoles === []) {
                $this->settings->forget(self::SettingKey);

                return;
            }

            $this->settings->set(self::SettingKey, (string) json_encode([
                'consoles' => array_values(array_map(static fn (PairedConsole $c): array => $c->toArray(), $consoles)),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        };

        $repository = $this->cache->store(self::cacheStore());

        if ($repository->getStore() instanceof LockProvider) {
            $repository->getStore()->lock(self::LockKey, 10)->block(5, $apply);

            return;
        }

        $apply();
    }

    private static function cacheStore(): ?string
    {
        $store = config('ops.agent.cache_store');

        return is_string($store) && $store !== '' ? $store : null;
    }

    private static function label(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $clean = trim((string) preg_replace('/\p{Cc}/u', '', $label));
        $clean = mb_substr($clean, 0, self::LabelMaxLength);

        return $clean === '' ? null : $clean;
    }
}
