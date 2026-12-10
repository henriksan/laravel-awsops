<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Contracts\Cache\Factory;
use LaravelAwsOps\Contracts\SettingsStore;
use Throwable;

/**
 * The member's one pending pairing code: 10 Crockford base32 characters
 * (about 50 bits), valid for 10 minutes and once. Only its SHA-256 hash is
 * stored, in the SettingsStore; single use is claimed atomically with
 * Cache::add on ops.agent.cache_store, as nonces are. Five wrong tries
 * burn the code, and issuing a new code replaces the old one.
 */
final class PairingCodes
{
    public const string SettingKey = 'agent.pairing_code';

    public const int TtlSeconds = 600;

    public const int MaxFailures = 5;

    public const int Length = 10;

    public const string Alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** Under ActController::ReservedCachePrefix, so act:cache can never forget it. */
    public const string MarkerPrefix = 'ops-agent:pairing:';

    private const string NormalizedPattern = '/^[0-9A-HJKMNP-TV-Z]{10}\z/';

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Factory $cache,
    ) {}

    public function issue(): IssuedPairingCode
    {
        $code = '';

        for ($i = 0; $i < self::Length; $i++) {
            $code .= self::Alphabet[random_int(0, strlen(self::Alphabet) - 1)];
        }

        $expiresAt = now()->toImmutable()->addSeconds(self::TtlSeconds);

        $this->save(hash('sha256', $code), $expiresAt->getTimestamp(), 0);

        return new IssuedPairingCode(substr($code, 0, 5).'-'.substr($code, 5), $expiresAt);
    }

    /** The code without case, spaces or dashes, or null when it cannot be one. */
    public static function normalize(#[\SensitiveParameter] string $code): ?string
    {
        $normalized = str_replace([' ', '-'], '', strtoupper($code));

        return preg_match(self::NormalizedPattern, $normalized) === 1 ? $normalized : null;
    }

    public function consume(#[\SensitiveParameter] string $code): PairingCodeCheck
    {
        $record = $this->record();

        if ($record === null) {
            return PairingCodeCheck::Missing;
        }

        if (now()->getTimestamp() >= $record['expires_at']) {
            $this->settings->forget(self::SettingKey);

            return PairingCodeCheck::Expired;
        }

        $normalized = self::normalize($code);

        if ($normalized === null || ! hash_equals($record['hash'], hash('sha256', $normalized))) {
            $failures = $record['failures'] + 1;

            if ($failures >= self::MaxFailures) {
                $this->settings->forget(self::SettingKey);
            } else {
                $this->save($record['hash'], $record['expires_at'], $failures);
            }

            return PairingCodeCheck::Wrong;
        }

        $claimed = $this->cache->store(self::cacheStore())->add(self::MarkerPrefix.$record['hash'], true, self::TtlSeconds);

        $this->settings->forget(self::SettingKey);

        return $claimed ? PairingCodeCheck::Accepted : PairingCodeCheck::Used;
    }

    /**
     * @return array{hash: string, expires_at: int, failures: int}|null
     */
    private function record(): ?array
    {
        try {
            $value = $this->settings->get(self::SettingKey);
        } catch (Throwable) {
            return null;
        }

        $decoded = $value === null ? null : json_decode($value, true);

        if (! is_array($decoded)
            || ! is_string($decoded['hash'] ?? null)
            || preg_match('/^[0-9a-f]{64}\z/', $decoded['hash']) !== 1
            || ! is_int($decoded['expires_at'] ?? null)
            || ! is_int($decoded['failures'] ?? null)) {
            return null;
        }

        return ['hash' => $decoded['hash'], 'expires_at' => $decoded['expires_at'], 'failures' => $decoded['failures']];
    }

    private function save(string $hash, int $expiresAt, int $failures): void
    {
        $this->settings->set(self::SettingKey, (string) json_encode([
            'hash' => $hash,
            'expires_at' => $expiresAt,
            'failures' => $failures,
        ], JSON_THROW_ON_ERROR));
    }

    private static function cacheStore(): ?string
    {
        $store = config('ops.agent.cache_store');

        return is_string($store) && $store !== '' ? $store : null;
    }
}
