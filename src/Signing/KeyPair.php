<?php

declare(strict_types=1);

namespace LaravelAwsOps\Signing;

use InvalidArgumentException;
use LogicException;
use SodiumException;

/**
 * An Ed25519 key pair. The secret key never leaves this object except
 * through exportSecretKey(), which only AppKeys calls to store it.
 *
 * var_export() ignores __debugInfo(), so a KeyPair must never be passed to it.
 */
final readonly class KeyPair
{
    public const int PublicKeyBytes = 32;

    public const int SecretKeyBytes = 64;

    public const int SignatureBytes = 64;

    public const int SeedBytes = 32;

    /**
     * @param  non-empty-string  $secretKey  sodium's 64-byte secret key
     */
    private function __construct(
        #[\SensitiveParameter] private string $secretKey,
        public string $publicKey,
    ) {}

    public static function generate(): self
    {
        $pair = sodium_crypto_sign_keypair();

        return new self(sodium_crypto_sign_secretkey($pair), sodium_crypto_sign_publickey($pair));
    }

    public static function fromSeed(#[\SensitiveParameter] string $seed): self
    {
        if (strlen($seed) !== self::SeedBytes) {
            throw new InvalidArgumentException('An Ed25519 seed is 32 bytes.');
        }

        $pair = sodium_crypto_sign_seed_keypair($seed);

        return new self(sodium_crypto_sign_secretkey($pair), sodium_crypto_sign_publickey($pair));
    }

    public static function fromSecretKey(#[\SensitiveParameter] string $secretKey): self
    {
        if (strlen($secretKey) !== self::SecretKeyBytes) {
            throw new InvalidArgumentException('Not an Ed25519 secret key.');
        }

        try {
            $publicKey = sodium_crypto_sign_publickey_from_secretkey($secretKey);
        } catch (SodiumException) {
            throw new InvalidArgumentException('Not an Ed25519 secret key.');
        }

        if (! hash_equals(substr($secretKey, 32), $publicKey)) {
            throw new InvalidArgumentException('Not an Ed25519 secret key.');
        }

        return new self($secretKey, $publicKey);
    }

    public function keyId(): string
    {
        return self::fingerprint($this->publicKey);
    }

    /** Lower-case hex SHA-256 of the raw 32-byte public key. */
    public static function fingerprint(string $publicKey): string
    {
        return hash('sha256', $publicKey);
    }

    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey);
    }

    /**
     * The secret key, base64. Only AppKeys may call this, to store it.
     *
     * @internal
     */
    public function exportSecretKey(): string
    {
        return base64_encode($this->secretKey);
    }

    public function sign(string $message): string
    {
        return sodium_crypto_sign_detached($message, $this->secretKey);
    }

    /** Never throws: wrong lengths or a bad signature return false. */
    public static function verify(string $publicKey, string $message, string $signature): bool
    {
        if (strlen($publicKey) !== self::PublicKeyBytes || strlen($signature) !== self::SignatureBytes) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
        } catch (SodiumException) {
            return false;
        }
    }

    /** The raw public key from strict base64, or null unless it is 32 bytes. */
    public static function publicKeyFromBase64(string $b64): ?string
    {
        $raw = base64_decode($b64, true);

        return is_string($raw) && strlen($raw) === self::PublicKeyBytes ? $raw : null;
    }

    /**
     * @return array{keyId: string, publicKey: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId(), 'publicKey' => $this->publicKeyBase64()];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A signing key is never serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A signing key is never serialized.');
    }
}
