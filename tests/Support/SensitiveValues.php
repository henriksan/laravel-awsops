<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Illuminate\Testing\TestResponse;
use LaravelAwsOps\Secrets\SensitiveKeys;

/**
 * The independent oracle for the agent's no-secrets proofs: which values
 * must never appear in an answer. It does not use SecretScrubber, so a
 * scrubber bug cannot hide itself.
 *
 * Collected: string config leaves of at least MinLength characters whose
 * nearest non-numeric key is sensitive (custom patterns included) or that
 * are credential URLs; the same over the environment; and the extras. Each
 * value is also added in its JSON-escaped forms.
 */
final class SensitiveValues
{
    public const int MinLength = 8;

    /**
     * @param  list<string>  $extra
     * @return list<string>
     */
    public static function collect(array $extra = []): array
    {
        $keys = SensitiveKeys::fromConfig();
        $values = [];

        $consider = static function (string $value, ?string $name) use (&$values, $keys): void {
            if (strlen($value) < self::MinLength) {
                return;
            }

            if (($name !== null && $keys->isSensitiveKey(strtoupper($name))) || SensitiveKeys::isCredentialUrl($value)) {
                $values[] = $value;
            }
        };

        $walk = static function (array $items, ?string $nearest) use (&$walk, $consider): void {
            foreach ($items as $key => $item) {
                $name = is_string($key) && ! is_numeric($key) ? $key : $nearest;

                if (is_array($item)) {
                    $walk($item, $name);
                } elseif (is_string($item)) {
                    $consider($item, $name);
                }
            }
        };

        $walk(config()->all(), null);

        foreach (getenv() as $name => $value) {
            $consider($value, (string) $name);
        }

        foreach ($extra as $value) {
            if ($value !== '') {
                $values[] = $value;
            }
        }

        $all = [];

        foreach (array_unique($values) as $value) {
            $all[] = $value;

            foreach ([0, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
                $encoded = json_encode($value, $flags);

                if (is_string($encoded)) {
                    $all[] = substr($encoded, 1, -1);
                }
            }
        }

        return array_values(array_unique($all));
    }

    /**
     * Every value found in the response body or in any header value.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function leaksIn(TestResponse $response, array $values): array
    {
        $haystacks = [(string) $response->baseResponse->getContent()];

        foreach ($response->headers->all() as $headerValues) {
            foreach ($headerValues as $headerValue) {
                $haystacks[] = (string) $headerValue;
            }
        }

        $found = [];

        foreach ($values as $value) {
            foreach ($haystacks as $haystack) {
                if (str_contains($haystack, $value)) {
                    $found[] = $value;

                    break;
                }
            }
        }

        return $found;
    }
}
