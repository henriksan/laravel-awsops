<?php

declare(strict_types=1);

namespace LaravelAwsOps\Support;

use InvalidArgumentException;

/**
 * A Composer PHP constraint (require.php) read as a union of version
 * intervals, used only to choose the PHP minor of the AWS kit's image.
 *
 * It reads Composer's grammar: `||` and `|` alternatives, comma or space
 * conjunctions, ^ ~ >= > <= < = == != <>, wildcards, `*` and hyphen ranges.
 * Anything else (stability flags, dev- branches, ^0.x, 4-part versions,
 * aliases, wildcards after an operator) is refused rather than guessed.
 *
 * "Allows a minor" means allows that minor's newest patch releases: the
 * FrankenPHP php<minor> image tag follows the newest patch, so `8.4.3` or
 * `<8.4.5` do not allow 8.4, while `>=8.4.5` and `~8.4.0` do.
 */
final class PhpConstraint
{
    /**
     * Each interval is [lower, upper]; a bound is [major, minor, patch, inclusive] or null (unbounded).
     *
     * @param  list<array{0: ?array{0: int, 1: int, 2: int, 3: bool}, 1: ?array{0: int, 1: int, 2: int, 3: bool}}>  $intervals
     */
    private function __construct(private readonly array $intervals) {}

    public static function parse(string $constraint): self
    {
        $text = trim($constraint);

        if ($text === '') {
            throw new InvalidArgumentException("'{$constraint}' is not a version constraint the kit reads (empty constraint)");
        }

        $text = (string) preg_replace('/(<>|!=|>=|<=|==|[<>=^~])\s+/', '$1', $text);
        $text = (string) preg_replace('/\s+-\s+/', '---', $text);

        $union = [];

        foreach (preg_split('/\s*\|\|?\s*/', $text) ?: [] as $alternative) {
            if ($alternative === '') {
                throw new InvalidArgumentException("'{$constraint}' is not a version constraint the kit reads (empty alternative)");
            }

            $intervals = [[null, null]];

            foreach (preg_split('/\s*,\s*|\s+/', $alternative) ?: [] as $atom) {
                if ($atom === '') {
                    throw new InvalidArgumentException("'{$alternative}' is not a version constraint the kit reads (empty part)");
                }

                $intervals = self::intersect($intervals, self::atom($atom));
            }

            array_push($union, ...$intervals);
        }

        return new self($union);
    }

    public function allowsMinor(int $major, int $minor): bool
    {
        foreach ($this->intervals as [$lower, $upper]) {
            $lowerOk = $lower === null || [$lower[0], $lower[1]] <= [$major, $minor];
            $upperOk = $upper === null || [$upper[0], $upper[1], $upper[2]] >= [$major, $minor + 1, 0];

            if ($lowerOk && $upperOk) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{0: ?array{0: int, 1: int, 2: int, 3: bool}, 1: ?array{0: int, 1: int, 2: int, 3: bool}}>
     */
    private static function atom(string $atom): array
    {
        $refuse = static fn (string $why): InvalidArgumentException => new InvalidArgumentException("'{$atom}' is not a version constraint the kit reads ({$why})");

        if (str_contains($atom, '---')) {
            $sides = explode('---', $atom);

            if (count($sides) !== 2) {
                throw $refuse('hyphen range');
            }

            $from = self::version($sides[0]) ?? throw $refuse('hyphen range start');
            $to = self::version($sides[1]) ?? throw $refuse('hyphen range end');

            $upper = match ($to['parts']) {
                3 => [$to['v'][0], $to['v'][1], $to['v'][2], true],
                2 => [$to['v'][0], $to['v'][1] + 1, 0, false],
                default => [$to['v'][0] + 1, 0, 0, false],
            };

            return [[[...$from['v'], true], $upper]];
        }

        if (preg_match('/^(<>|!=|>=|<=|==|<|>|=|\^|~)?(.*)$/', $atom, $match) !== 1) {
            throw $refuse('unreadable');
        }

        $operator = $match[1];
        $rest = $match[2];
        $plain = in_array($operator, ['', '=', '=='], true);

        if ($rest === '') {
            throw $refuse('no version');
        }

        if ($rest === '*') {
            if (! $plain) {
                throw $refuse('wildcard after an operator');
            }

            return [[null, null]];
        }

        if (preg_match('/^v?(\d+)(?:\.(\d+))?\.[*xX]$/', $rest, $wild) === 1) {
            if (! $plain) {
                throw $refuse('wildcard after an operator');
            }

            $major = (int) $wild[1];

            if (! isset($wild[2])) {
                return [[[$major, 0, 0, true], [$major + 1, 0, 0, false]]];
            }

            $minor = (int) $wild[2];

            return [[[$major, $minor, 0, true], [$major, $minor + 1, 0, false]]];
        }

        $version = self::version($rest) ?? throw $refuse('not a version');
        [$x, $y, $z] = $version['v'];

        return match ($operator) {
            '', '=', '==' => [[[$x, $y, $z, true], [$x, $y, $z, true]]],
            '^' => $x >= 1 ? [[[$x, $y, $z, true], [$x + 1, 0, 0, false]]] : throw $refuse('^0.x'),
            '~' => $version['parts'] === 3
                ? [[[$x, $y, $z, true], [$x, $y + 1, 0, false]]]
                : [[[$x, $y, $z, true], [$x + 1, 0, 0, false]]],
            '>=' => [[[$x, $y, $z, true], null]],
            '>' => [[[$x, $y, $z, false], null]],
            '<=' => [[null, [$x, $y, $z, true]]],
            '<' => [[null, [$x, $y, $z, false]]],
            '!=', '<>' => [[null, [$x, $y, $z, false]], [[$x, $y, $z, false], null]],
        };
    }

    /**
     * @return array{v: array{0: int, 1: int, 2: int}, parts: int}|null
     */
    private static function version(string $text): ?array
    {
        if (preg_match('/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $text, $match) !== 1) {
            return null;
        }

        $parts = count($match) - 1;

        return ['v' => [(int) $match[1], (int) ($match[2] ?? 0), (int) ($match[3] ?? 0)], 'parts' => $parts];
    }

    /**
     * @param  list<array{0: ?array{0: int, 1: int, 2: int, 3: bool}, 1: ?array{0: int, 1: int, 2: int, 3: bool}}>  $left
     * @param  list<array{0: ?array{0: int, 1: int, 2: int, 3: bool}, 1: ?array{0: int, 1: int, 2: int, 3: bool}}>  $right
     * @return list<array{0: ?array{0: int, 1: int, 2: int, 3: bool}, 1: ?array{0: int, 1: int, 2: int, 3: bool}}>
     */
    private static function intersect(array $left, array $right): array
    {
        $result = [];

        foreach ($left as [$lowerA, $upperA]) {
            foreach ($right as [$lowerB, $upperB]) {
                $lower = self::tighter($lowerA, $lowerB, 1);
                $upper = self::tighter($upperA, $upperB, -1);

                if ($lower !== null && $upper !== null) {
                    $order = [$lower[0], $lower[1], $lower[2]] <=> [$upper[0], $upper[1], $upper[2]];

                    if ($order > 0 || ($order === 0 && ! ($lower[3] && $upper[3]))) {
                        continue;
                    }
                }

                $result[] = [$lower, $upper];
            }
        }

        return $result;
    }

    /**
     * The tighter of two bounds: the larger lower bound ($direction 1) or the
     * smaller upper bound ($direction -1); the exclusive one wins a tie.
     *
     * @param  ?array{0: int, 1: int, 2: int, 3: bool}  $a
     * @param  ?array{0: int, 1: int, 2: int, 3: bool}  $b
     * @return ?array{0: int, 1: int, 2: int, 3: bool}
     */
    private static function tighter(?array $a, ?array $b, int $direction): ?array
    {
        if ($a === null) {
            return $b;
        }

        if ($b === null) {
            return $a;
        }

        $order = ([$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]) * $direction;

        if ($order !== 0) {
            return $order > 0 ? $a : $b;
        }

        return $a[3] ? $b : $a;
    }
}
