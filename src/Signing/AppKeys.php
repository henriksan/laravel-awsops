<?php

declare(strict_types=1);

namespace LaravelAwsOps\Signing;

use InvalidArgumentException;
use LaravelAwsOps\Contracts\SettingsStore;
use LogicException;
use RuntimeException;

/**
 * This app's Ed25519 key pair, kept in the SettingsStore (encrypted at
 * rest by the default store). current() is always the signing key: it
 * signs requests as a console and responses as an agent.
 *
 * A console key rotation keeps a pending key beside it until every member
 * trusts it (beginRotation), then promotes it and remembers the replaced
 * key's public fingerprint (completeRotation) until every member dropped
 * it (finishRetiring). The old secret is discarded at the switch.
 */
final class AppKeys
{
    public const string SettingKey = 'signing.ed25519_secret_key';

    public const string PendingSettingKey = 'signing.ed25519_pending_secret_key';

    /** Holds only a public fingerprint. */
    public const string RetiringSettingKey = 'signing.retiring_key_id';

    public function __construct(private readonly SettingsStore $settings) {}

    public function exists(): bool
    {
        return $this->settings->get(self::SettingKey) !== null;
    }

    /**
     * The stored key pair, or null when none was created yet.
     *
     * @throws RuntimeException when the stored value is not a valid key
     */
    public function current(): ?KeyPair
    {
        return $this->decode(self::SettingKey, 'signing key');
    }

    /**
     * The key a rotation in progress will switch to, or null.
     *
     * @throws RuntimeException when the stored value is not a valid key
     */
    public function pending(): ?KeyPair
    {
        return $this->decode(self::PendingSettingKey, 'pending signing key');
    }

    /**
     * Start (or resume) a rotation: the pending key, created when there is
     * none. current() keeps signing until completeRotation().
     *
     * @throws LogicException when this app has no signing key
     */
    public function beginRotation(): KeyPair
    {
        if ($this->current() === null) {
            throw new LogicException('This app has no signing key to rotate; run php artisan ops:keys.');
        }

        $pending = $this->pending();

        if ($pending !== null) {
            return $pending;
        }

        $pending = KeyPair::generate();
        $this->settings->set(self::PendingSettingKey, $pending->exportSecretKey());

        return $pending;
    }

    /**
     * Switch to the pending key and remember which key it replaces; the old
     * secret is discarded.
     *
     * @throws LogicException when no rotation is pending
     */
    public function completeRotation(): KeyPair
    {
        $pending = $this->pending() ?? throw new LogicException('No console key rotation is pending.');
        $current = $this->current();

        if ($current !== null && $current->keyId() === $pending->keyId()) {
            // A crash after the switch: only the pending copy is left over.
            $this->settings->forget(self::PendingSettingKey);

            return $current;
        }

        if ($current !== null) {
            $this->settings->set(self::RetiringSettingKey, $current->keyId());
        }

        $this->store($pending);
        $this->settings->forget(self::PendingSettingKey);

        return $pending;
    }

    /** The fingerprint of the key the last rotation replaced, until every member dropped it. */
    public function retiringKeyId(): ?string
    {
        return $this->settings->get(self::RetiringSettingKey);
    }

    public function finishRetiring(): void
    {
        $this->settings->forget(self::RetiringSettingKey);
    }

    public function create(): KeyPair
    {
        if ($this->exists()) {
            throw new LogicException('This app already has a signing key; rotate it instead.');
        }

        return $this->store(KeyPair::generate());
    }

    /** An immediate rotation (ops:keys --rotate): any console rotation in progress is dropped. */
    public function rotate(): KeyPair
    {
        $key = $this->store(KeyPair::generate());
        $this->settings->forget(self::PendingSettingKey);
        $this->settings->forget(self::RetiringSettingKey);

        return $key;
    }

    private function decode(string $settingKey, string $what): ?KeyPair
    {
        $stored = $this->settings->get($settingKey);

        if ($stored === null) {
            return null;
        }

        $raw = base64_decode($stored, true);

        try {
            if ($raw === false) {
                throw new InvalidArgumentException('Not an Ed25519 secret key.');
            }

            return KeyPair::fromSecretKey($raw);
        } catch (InvalidArgumentException) {
            throw new RuntimeException("The stored {$what} (settings key {$settingKey}) is not a valid Ed25519 key; run php artisan ops:keys --rotate.");
        }
    }

    private function store(KeyPair $key): KeyPair
    {
        $this->settings->set(self::SettingKey, $key->exportSecretKey());

        return $key;
    }
}
