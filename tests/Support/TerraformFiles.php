<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

/**
 * Reads the Terraform module (terraform/modules/laravel-fargate-app) for
 * pest guards. A small, string-aware HCL reader: enough to find blocks,
 * declarations and IAM action lists, not a full parser.
 */
final class TerraformFiles
{
    public const string Module = 'terraform/modules/laravel-fargate-app';

    public static function moduleDir(): string
    {
        return PackageFiles::path(self::Module);
    }

    /**
     * Every *.tf file directly in the module directory (not tests/),
     * concatenated in name order, full-line comments stripped.
     */
    public static function moduleSource(): string
    {
        $files = glob(self::moduleDir().'/*.tf') ?: [];
        sort($files);

        return implode("\n", array_map(
            static fn (string $file): string => self::stripComments((string) file_get_contents($file)),
            $files,
        ));
    }

    /** One module file, full-line comments stripped. */
    public static function file(string $relative): string
    {
        return self::stripComments((string) file_get_contents(self::moduleDir().'/'.$relative));
    }

    /**
     * The module's infra-modes.json, decoded.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function infraModes(): array
    {
        /** @var array<string, array<string, mixed>> $modes */
        $modes = json_decode((string) file_get_contents(self::moduleDir().'/infra-modes.json'), true, 512, JSON_THROW_ON_ERROR);

        return $modes;
    }

    /**
     * The first block whose header matches (e.g. `resource "aws_eip" "nat"`),
     * from its header to its closing brace; null when there is none.
     */
    public static function block(string $source, string $header): ?string
    {
        $pattern = '/^[ \t]*'.implode('\s+', array_map(
            static fn (string $part): string => preg_quote($part, '/'),
            preg_split('/\s+/', trim($header), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        )).'\s*\{/m';

        if (preg_match($pattern, $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = $match[0][1];
        $open = $start + strlen($match[0][0]) - 1;
        $end = self::closingBrace($source, $open);

        return $end === null ? null : ltrim(substr($source, $start, $end - $start + 1));
    }

    /**
     * Every quoted string inside each `Action = [ … ]` list, in order.
     *
     * @return list<string>
     */
    public static function actionLists(string $source): array
    {
        $actions = [];

        if (preg_match_all('/\bAction\s*=\s*\[/', $source, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        foreach ($matches[0] as [$text, $offset]) {
            $position = $offset + strlen($text);
            $length = strlen($source);

            while ($position < $length && $source[$position] !== ']') {
                if ($source[$position] === '"') {
                    [$value, $position] = self::readString($source, $position);
                    $actions[] = $value;

                    continue;
                }

                $position++;
            }
        }

        return $actions;
    }

    /**
     * The names of every `<kind> "<type>" "<name>"` block.
     *
     * @return list<string>
     */
    public static function declarations(string $source, string $kind, string $type): array
    {
        preg_match_all(
            '/^[ \t]*'.preg_quote($kind, '/').'\s+"'.preg_quote($type, '/').'"\s+"([^"]+)"\s*\{/m',
            $source,
            $matches,
        );

        return array_values($matches[1]);
    }

    /** Drops lines whose first non-blank characters are # or //. */
    private static function stripComments(string $source): string
    {
        return (string) preg_replace('/^[ \t]*(#|\/\/).*$/m', '', $source);
    }

    /** Offset of the brace closing the one at $open, skipping quoted strings; null if unbalanced. */
    private static function closingBrace(string $source, int $open): ?int
    {
        $depth = 0;
        $length = strlen($source);

        for ($position = $open; $position < $length; $position++) {
            $character = $source[$position];

            if ($character === '"') {
                [, $next] = self::readString($source, $position);
                $position = $next - 1;

                continue;
            }

            if ($character === '{') {
                $depth++;
            } elseif ($character === '}') {
                $depth--;

                if ($depth === 0) {
                    return $position;
                }
            }
        }

        return null;
    }

    /**
     * Reads the quoted string starting at $position (a `"`), honouring `\`
     * escapes; `${…}`/`%{…}` interpolations (which may hold quoted strings
     * of their own) are kept verbatim.
     *
     * @return array{0: string, 1: int} the raw contents and the offset after the closing quote
     */
    private static function readString(string $source, int $position): array
    {
        $value = '';
        $length = strlen($source);

        for ($index = $position + 1; $index < $length; $index++) {
            $character = $source[$index];

            if ($character === '\\') {
                $value .= $character.($source[$index + 1] ?? '');
                $index++;

                continue;
            }

            if ($character === '"') {
                return [$value, $index + 1];
            }

            if (($character === '$' || $character === '%') && ($source[$index + 1] ?? '') === '{') {
                $end = self::closingBrace($source, $index + 1) ?? $length - 1;
                $value .= substr($source, $index, $end - $index + 1);
                $index = $end;

                continue;
            }

            $value .= $character;
        }

        return [$value, $length];
    }
}
