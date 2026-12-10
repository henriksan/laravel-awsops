<?php

declare(strict_types=1);

namespace LaravelAwsOps\Secrets;

/**
 * Which settings of the console's Secrets page are secret, so masked: a
 * key whose name has a word part (split on _) containing one of the
 * configured patterns (ops.secrets.sensitive_patterns: SECRET, PASSWORD,
 * TOKEN, KEY…), unless its last part is ID (GOOGLE_CLIENT_ID, AWS_ACCESS_KEY_ID:
 * identifiers, not secrets); and, whatever the key, a value that is a URL
 * with credentials (scheme://user:pass@host). It errs on the side of
 * masking: APIKEY or OAUTH match too.
 */
final readonly class SensitiveKeys
{
    /** A URL with a userinfo part: scheme://user[:pass]@host. */
    public const string CredentialUrl = '/^[a-z][a-z0-9+.\-]*:\/\/[^\/?#@\s]+@/i';

    /**
     * @param  list<string>  $patterns  upper case
     */
    public function __construct(public array $patterns) {}

    public static function fromConfig(): self
    {
        return new self(array_values(array_filter(array_map(
            fn (mixed $pattern): string => strtoupper(trim((string) $pattern)),
            (array) config('ops.secrets.sensitive_patterns', []),
        ), fn (string $pattern): bool => $pattern !== '')));
    }

    public function isSensitiveKey(string $key): bool
    {
        $parts = array_values(array_filter(explode('_', strtoupper($key)), fn (string $part): bool => $part !== ''));

        if ($parts === [] || end($parts) === 'ID') {
            return false;
        }

        foreach ($parts as $part) {
            foreach ($this->patterns as $pattern) {
                if (str_contains($part, $pattern)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isCredentialUrl(string $value): bool
    {
        return preg_match(self::CredentialUrl, trim($value)) === 1;
    }

    public function isSensitive(string $key, ?string $value): bool
    {
        return $this->isSensitiveKey($key) || ($value !== null && self::isCredentialUrl($value));
    }
}
