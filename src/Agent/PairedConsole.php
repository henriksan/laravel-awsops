<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Signing\KeyPair;
use Throwable;

/**
 * One console key this agent trusts because it was paired with a one-time
 * code, as kept in the SettingsStore under agent.paired_consoles.
 */
final readonly class PairedConsole
{
    private const string KeyIdPattern = '/^[0-9a-f]{64}\z/';

    /**
     * @param  string  $publicKey  raw 32 bytes
     * @param  string|null  $replaces  the key id of the key this one succeeds
     */
    public function __construct(
        public string $keyId,
        public string $publicKey,
        public ?string $label,
        public ?string $operator,
        public CarbonImmutable $pairedAt,
        public ?string $replaces = null,
    ) {}

    /**
     * @return array{public_key: string, label: string|null, operator: string|null, paired_at: string, replaces: string|null}
     */
    public function toArray(): array
    {
        return [
            'public_key' => base64_encode($this->publicKey),
            'label' => $this->label,
            'operator' => $this->operator,
            'paired_at' => $this->pairedAt->toIso8601String(),
            'replaces' => $this->replaces,
        ];
    }

    /** The entry, or null when it is not a valid paired console. */
    public static function fromArray(mixed $entry): ?self
    {
        if (! is_array($entry) || ! is_string($entry['public_key'] ?? null)) {
            return null;
        }

        $raw = KeyPair::publicKeyFromBase64($entry['public_key']);

        if ($raw === null) {
            return null;
        }

        $replaces = $entry['replaces'] ?? null;

        if ($replaces !== null && (! is_string($replaces) || preg_match(self::KeyIdPattern, $replaces) !== 1)) {
            return null;
        }

        $label = $entry['label'] ?? null;
        $operator = $entry['operator'] ?? null;

        try {
            $pairedAt = is_string($entry['paired_at'] ?? null)
                ? CarbonImmutable::parse($entry['paired_at'])
                : CarbonImmutable::createFromTimestamp(0);
        } catch (Throwable) {
            $pairedAt = CarbonImmutable::createFromTimestamp(0);
        }

        return new self(
            KeyPair::fingerprint($raw),
            $raw,
            is_string($label) ? $label : null,
            is_string($operator) ? $operator : null,
            $pairedAt,
            $replaces,
        );
    }
}
