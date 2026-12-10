<?php

declare(strict_types=1);

namespace LaravelAwsOps\GitHub;

/**
 * The mode on main (aws/terraform/mode.auto.tfvars): infra_mode = "…" and
 * any other assignment, which overrides that mode's value (a size variable
 * set explicitly wins over the mode). Comments (#, //) and blank lines are
 * skipped; values are shown as written, string quotes removed.
 */
final readonly class CurrentMode
{
    /**
     * @param  array<string, string>  $overrides  variable => value as written
     */
    public function __construct(
        public ?string $mode,
        public array $overrides = [],
    ) {}

    public static function fromTfvars(string $contents): self
    {
        $mode = null;
        $overrides = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '//')) {
                continue;
            }

            if (preg_match('/^([A-Za-z_][A-Za-z0-9_\-]*)\s*=\s*(.+)$/', $line, $match) !== 1) {
                continue;
            }

            $value = self::value($match[2]);

            if ($match[1] === 'infra_mode') {
                $mode = $value;
            } else {
                $overrides[$match[1]] = $value;
            }
        }

        return new self($mode !== '' ? $mode : null, $overrides);
    }

    public function hasOverrides(): bool
    {
        return $this->overrides !== [];
    }

    /** "abc" → abc; 4096 # note → 4096. */
    private static function value(string $raw): string
    {
        $raw = trim($raw);

        if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $raw, $match) === 1) {
            return stripcslashes($match[1]);
        }

        return trim((string) preg_replace('/\s+(#|\/\/).*$/', '', $raw));
    }
}
