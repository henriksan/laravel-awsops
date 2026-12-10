<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Signing\KeyPair;

/**
 * The console keys this agent trusts: the keys in ops.agent.consoles plus
 * the keys paired with ops:pair (PairedConsoles). At most two together (a
 * rotation); with more, the agent trusts none until the lists are fixed.
 * A config entry wins over a paired entry with the same key. A paired key
 * is granted every scope, so the agent's cap decides what it may do.
 * Invalid entries are skipped with a warning that names the config path,
 * never a value.
 */
final readonly class TrustedConsoles
{
    public const int MaxKeys = 2;

    /**
     * @param  array<string, TrustedConsole>  $consoles  by key id
     */
    private function __construct(
        private array $consoles,
        public bool $misconfigured,
    ) {}

    /** The keys in ops.agent.consoles only. */
    public static function fromConfig(Repository $config): self
    {
        $consoles = self::configured($config);

        if (count($consoles) > self::MaxKeys) {
            Log::warning('ops.agent.consoles lists more than two keys; the agent refuses every request until it lists at most two.');

            return new self([], true);
        }

        return new self($consoles, false);
    }

    /**
     * The config keys and the paired keys together. Exceptions from the
     * paired store propagate.
     */
    public static function from(Repository $config, PairedConsoles $paired): self
    {
        $consoles = self::configured($config);

        foreach ($paired->all() as $entry) {
            $consoles[$entry->keyId] ??= new TrustedConsole(
                $entry->keyId,
                $entry->publicKey,
                Scope::cases(),
                paired: true,
                replaces: $entry->replaces,
            );
        }

        if (count($consoles) > self::MaxKeys) {
            Log::warning('ops.agent.consoles and the paired console keys list more than two keys together; the agent refuses every request until at most two remain.');

            return new self([], true);
        }

        return new self($consoles, false);
    }

    public function find(string $keyId): ?TrustedConsole
    {
        return $this->misconfigured ? null : ($this->consoles[$keyId] ?? null);
    }

    /**
     * @return list<TrustedConsole>
     */
    public function all(): array
    {
        return $this->misconfigured ? [] : array_values($this->consoles);
    }

    public function has(string $keyId): bool
    {
        return $this->find($keyId) !== null;
    }

    public function count(): int
    {
        return count($this->all());
    }

    /**
     * The agent's own cap, ops.agent.scopes.
     *
     * @return list<Scope>
     */
    public static function cap(Repository $config): array
    {
        return Scope::listFrom($config->get('ops.agent.scopes'));
    }

    /**
     * @return array<string, TrustedConsole> by key id
     */
    private static function configured(Repository $config): array
    {
        $entries = $config->get('ops.agent.consoles');
        $consoles = [];

        foreach (is_array($entries) ? $entries : [] as $index => $entry) {
            $raw = is_array($entry) && is_string($entry['public_key'] ?? null)
                ? KeyPair::publicKeyFromBase64($entry['public_key'])
                : null;

            if ($raw === null) {
                Log::warning("ops.agent.consoles.{$index} is not a valid console key; it is ignored.");

                continue;
            }

            $keyId = KeyPair::fingerprint($raw);
            $consoles[$keyId] ??= new TrustedConsole($keyId, $raw, Scope::listFrom($entry['scopes'] ?? []));
        }

        return $consoles;
    }
}
