<?php

declare(strict_types=1);

namespace LaravelAwsOps\Secrets;

use Carbon\CarbonImmutable;
use JsonException;
use LogicException;
use SensitiveParameter;

/**
 * The current version of one settings secret: a flat JSON object
 * KEY => value. The values stay inside this object, server side: the page
 * gets the keys, the full values of non-sensitive keys and masks of the
 * sensitive ones only (entries(), SensitiveKeys), dumps show the keys
 * (__debugInfo), and it refuses to be serialized (Livewire state, cache,
 * queue).
 */
final class SecretSettings
{
    /** The largest SecretString AWS stores. */
    public const int MaxBytes = 65536;

    public const string Mask = '••••';

    /**
     * @param  array<string, scalar|null>  $values  as decoded, other keys written back untouched
     */
    private function __construct(
        public readonly ?string $versionId,
        public readonly ?CarbonImmutable $changedAt,
        #[SensitiveParameter] private readonly array $values,
    ) {}

    /** A secret with no value yet (no current version). */
    public static function empty(): self
    {
        return new self(null, null, []);
    }

    /**
     * @return self|null null when the secret is not one flat JSON object of
     *                   scalar values (the page then refuses to edit it)
     */
    public static function fromSecretString(?string $versionId, ?CarbonImmutable $changedAt, #[SensitiveParameter] string $secretString): ?self
    {
        try {
            $decoded = json_decode($secretString, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return null;
        }

        foreach ($decoded as $value) {
            if (! is_scalar($value) && $value !== null) {
                return null;
            }
        }

        /** @var array<string, scalar|null> $decoded */
        return new self($versionId, $changedAt, $decoded);
    }

    /**
     * What the page shows of a sensitive value: "••••" and its last four
     * characters for a value of 12 or more characters, "••••" alone for a
     * shorter one.
     */
    public static function mask(#[SensitiveParameter] string $value): string
    {
        return mb_strlen($value) >= 12 ? self::Mask.mb_substr($value, -4) : self::Mask;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /**
     * The keys, sorted, each with what the page may show: for a sensitive
     * one (SensitiveKeys) its mask(); for any other its full value.
     * "(empty)" for none.
     *
     * @return array<string, array{display: string, sensitive: bool}>
     */
    public function entries(SensitiveKeys $sensitive): array
    {
        $entries = [];

        foreach ($this->values as $key => $value) {
            $value = $value === null ? null : (string) $value;
            $isSensitive = $sensitive->isSensitive((string) $key, $value);

            $entries[(string) $key] = [
                'display' => $value === null || $value === '' ? '(empty)' : ($isSensitive ? self::mask($value) : $value),
                'sensitive' => $isSensitive,
            ];
        }

        ksort($entries, SORT_STRING);

        return $entries;
    }

    /**
     * The full value of a key that is not sensitive (key and value), for the
     * page's Replace; null for a sensitive or missing key.
     */
    public function plainValue(string $key, SensitiveKeys $sensitive): ?string
    {
        if (! $this->has($key)) {
            return null;
        }

        $value = (string) $this->values[$key];

        return $sensitive->isSensitive($key, $value) ? null : $value;
    }

    /**
     * The SecretString with $key set to $value (added or replaced), every
     * other key as it was.
     */
    public function withValue(string $key, #[SensitiveParameter] string $value): string
    {
        $values = $this->values;
        $values[$key] = $value;

        return self::encode($values);
    }

    /** The SecretString without $key. */
    public function without(string $key): string
    {
        $values = $this->values;
        unset($values[$key]);

        return self::encode($values);
    }

    /**
     * @param  array<string, scalar|null>  $values
     */
    private static function encode(#[SensitiveParameter] array $values): string
    {
        return json_encode($values, JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{versionId: ?string, keys: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['versionId' => $this->versionId, 'keys' => array_map('strval', array_keys($this->values))];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Secret settings are never serialized.');
    }
}
