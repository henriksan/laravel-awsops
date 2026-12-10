<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Secrets\SensitiveKeys;
use LogicException;

/**
 * Masks the values this app holds under sensitive names, wherever they
 * appear. An agent answer must never carry such a value, whatever produced
 * it: an artisan command's output, an echoed argument or a reader's bug.
 * It matches bare values, so it does not rely on key=value patterns.
 *
 * Collected (strings of at least MinLength characters):
 *  - config leaves whose own nearest non-numeric key is sensitive under
 *    SensitiveKeys::fromConfig(), custom patterns included. Only the nearest
 *    key counts, not every ancestor: otherwise each word listed under
 *    ops.secrets.sensitive_patterns would itself be masked everywhere;
 *  - environment entries with a sensitive name;
 *  - credential URLs, and the decoded password inside them;
 *  - app.key and app.previous_keys, with and without their base64: prefix.
 *
 * Shorter values are ordinary words (a password broker named "users"),
 * not credible credentials; masking them would mangle unrelated text.
 */
final readonly class SecretScrubber
{
    public const string Mask = LogRedactor::Mask;

    public const int MinLength = 6;

    public const int MaxDepth = 32;

    /**
     * @param  list<string>  $values  unique, longest first
     */
    private function __construct(#[\SensitiveParameter] private array $values) {}

    public static function fromEnvironment(): self
    {
        $keys = SensitiveKeys::fromConfig();
        $values = [];

        $consider = static function (string $value, bool $sensitiveName) use (&$values): void {
            $found = [];

            if ($sensitiveName) {
                $found[] = $value;
                $found[] = trim($value);
            }

            if (SensitiveKeys::isCredentialUrl($value)) {
                $found[] = trim($value);
                $found[] = rawurldecode((string) parse_url(trim($value), PHP_URL_PASS));
            }

            foreach ($found as $candidate) {
                if (mb_strlen($candidate) >= self::MinLength) {
                    $values[$candidate] = true;
                }
            }
        };

        $walk = static function (array $items, ?string $nearest, int $depth) use (&$walk, $consider, $keys): void {
            if ($depth > self::MaxDepth) {
                return;
            }

            foreach ($items as $key => $item) {
                $name = is_string($key) && ! is_numeric($key) ? $key : $nearest;

                if (is_array($item)) {
                    $walk($item, $name, $depth + 1);
                } elseif (is_string($item)) {
                    $consider($item, $name !== null && $keys->isSensitiveKey($name));
                }
            }
        };

        $walk(config()->all(), null, 0);

        foreach ([getenv(), $_ENV] as $variables) {
            foreach ($variables as $name => $value) {
                if (is_string($value)) {
                    $consider($value, is_string($name) && $keys->isSensitiveKey($name));
                }
            }
        }

        $appKeys = [config('app.key'), ...(is_array($previous = config('app.previous_keys')) ? $previous : [])];

        foreach ($appKeys as $appKey) {
            if (! is_string($appKey)) {
                continue;
            }

            $consider($appKey, true);

            if (str_starts_with($appKey, 'base64:')) {
                $consider(substr($appKey, 7), true);
            }
        }

        $list = array_map(strval(...), array_keys($values));
        usort($list, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return new self($list);
    }

    public function scrubText(string $text): string
    {
        return $this->values === [] ? $text : str_replace($this->values, self::Mask, $text);
    }

    /**
     * Strings and string keys are scrubbed; ints, floats, bools and null are
     * kept; anything else, or data nested deeper than MaxDepth, is masked.
     */
    public function scrubData(mixed $data, int $depth = 0): mixed
    {
        if ($depth > self::MaxDepth) {
            return self::Mask;
        }

        if (is_string($data)) {
            return $this->scrubText($data);
        }

        if (is_int($data) || is_float($data) || is_bool($data) || $data === null) {
            return $data;
        }

        if (! is_array($data)) {
            return self::Mask;
        }

        $clean = [];

        foreach ($data as $key => $value) {
            $clean[is_string($key) ? $this->scrubText($key) : $key] = $this->scrubData($value, $depth + 1);
        }

        return $clean;
    }

    /**
     * @return array{values: int}
     */
    public function __debugInfo(): array
    {
        return ['values' => count($this->values)];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('The secret scrubber is never serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('The secret scrubber is never serialized.');
    }
}
