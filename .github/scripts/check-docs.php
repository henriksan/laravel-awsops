<?php

declare(strict_types=1);

/*
 * Checks every link in the public tree's markdown: relative file, directory
 * and image links must resolve, #anchors must name a heading (GitHub's slugs)
 * or an explicit <a id>, #L line anchors must stay inside the file, and in the
 * development repository nothing may link outside the public tree. External
 * links (http, https, mailto) are not fetched.
 *
 *   php .github/scripts/check-docs.php [--root=DIR]
 *
 * Exit codes: 0 clean, 1 findings, 2 usage or configuration error.
 */

namespace LaravelAwsOps\Tools;

use InvalidArgumentException;

require_once __DIR__.'/PublicTree.php';

final class DocsCheck
{
    /** @var array<string, list<string>> anchors per markdown file */
    private static array $anchors = [];

    /**
     * The markdown files to check: every public *.md, but only the README of
     * the fresh-app example (the rest of it is framework boilerplate).
     *
     * @return list<string>
     */
    public static function markdownFiles(string $root): array
    {
        return array_values(array_filter(
            PublicTree::files($root),
            static fn (string $path): bool => str_ends_with(strtolower($path), '.md')
                && (! str_starts_with($path, 'examples/fresh-app/') || $path === 'examples/fresh-app/README.md'),
        ));
    }

    /**
     * The file's lines with fenced code blocks blanked (line numbers kept).
     *
     * @return list<string>
     */
    public static function proseLines(string $markdown): array
    {
        $lines = preg_split('~\R~', $markdown) ?: [];
        $fence = null;

        foreach ($lines as $index => $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                if ($fence === null) {
                    $fence = $match[1];
                    $lines[$index] = '';

                    continue;
                }

                if ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence) && trim(substr(ltrim($line), strlen($match[1]))) === '') {
                    $fence = null;
                    $lines[$index] = '';

                    continue;
                }
            }

            if ($fence !== null) {
                $lines[$index] = '';
            }
        }

        return $lines;
    }

    public static function withoutCodeSpans(string $line): string
    {
        return (string) preg_replace_callback('~(`+)(.+?)(?<!`)\1(?!`)~', static fn (array $m): string => str_repeat(' ', strlen($m[0])), $line);
    }

    /**
     * GitHub's heading slug.
     */
    public static function slug(string $heading): string
    {
        $text = (string) preg_replace('~!?\[([^\]]*)\]\([^)]*\)~', '$1', $heading);
        $text = str_replace(['`', '*'], '', $text);
        $text = (string) preg_replace('~(?<![\p{L}\p{N}])_+|_+(?![\p{L}\p{N}])~u', '', $text);
        $text = (string) preg_replace('~<[^>]+>~', '', $text);
        $text = mb_strtolower(trim($text));
        $text = (string) preg_replace('~[^\p{L}\p{M}\p{N}\p{Pc} -]~u', '', $text);

        return str_replace(' ', '-', $text);
    }

    /**
     * Heading slugs (duplicates numbered -1, -2, …) and explicit <a id|name>.
     *
     * @return list<string>
     */
    public static function anchors(string $absolutePath): array
    {
        if (isset(self::$anchors[$absolutePath])) {
            return self::$anchors[$absolutePath];
        }

        $lines = self::proseLines((string) file_get_contents($absolutePath));
        $anchors = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $heading = null;

            if (preg_match('~^ {0,3}#{1,6}(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$~', $line, $match) === 1) {
                $heading = $match[1] ?? '';
            } elseif (trim($line) !== '' && preg_match('~^ {0,3}(?:=+|-+)[ \t]*$~', $lines[$index + 1] ?? '') === 1
                && ! preg_match('~^ {0,3}(?:[-*+>]|\d+[.)]|#|\|)~', $line) && trim($lines[$index - 1] ?? '') === '') {
                $heading = trim($line);
            }

            if ($heading !== null) {
                $slug = self::slug($heading);
                $count = $seen[$slug] ?? 0;
                $seen[$slug] = $count + 1;
                $anchors[] = $count === 0 ? $slug : $slug.'-'.$count;
            }

            preg_match_all('~<a\s[^>]*?\b(?:id|name)\s*=\s*["\']([^"\']+)["\']~i', $line, $explicit);
            array_push($anchors, ...$explicit[1]);
        }

        return self::$anchors[$absolutePath] = $anchors;
    }

    /**
     * Link targets of one prose line.
     *
     * @return list<string>
     */
    public static function targets(string $line): array
    {
        $line = self::withoutCodeSpans($line);
        $targets = [];

        preg_match_all('~\]\(\s*(?:<([^>]*)>|([^)\s]*))(?:\s+(?:"[^"]*"|\'[^\']*\'|\([^)]*\)))?\s*\)~', $line, $inline, PREG_SET_ORDER);
        foreach ($inline as $match) {
            $targets[] = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
        }

        if (preg_match('~^ {0,3}\[(?!\^)[^\]]+\]:\s*(?:<([^>]*)>|(\S+))~', $line, $reference) === 1) {
            $targets[] = ($reference[1] ?? '') !== '' ? $reference[1] : ($reference[2] ?? '');
        }

        preg_match_all('~\b(?:src|href)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $line, $html, PREG_SET_ORDER);
        foreach ($html as $match) {
            $targets[] = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
        }

        return array_values(array_filter($targets, static fn (string $target): bool => $target !== ''));
    }

    /**
     * @return list<string> one line per finding, "path:line: message"
     */
    public static function scan(string $root): array
    {
        $root = rtrim($root, '/');
        $development = PublicTree::allowList($root) !== null;
        $findings = [];

        foreach (self::markdownFiles($root) as $file) {
            foreach (self::proseLines((string) file_get_contents($root.'/'.$file)) as $index => $line) {
                foreach (self::targets($line) as $target) {
                    $problem = self::problem($root, $file, $target, $development);

                    if ($problem !== null) {
                        $findings[] = $file.':'.($index + 1).': '.$problem;
                    }
                }
            }
        }

        return $findings;
    }

    private static function problem(string $root, string $file, string $target, bool $development): ?string
    {
        if (preg_match('~^(?:https?|mailto):~i', $target) === 1) {
            return null;
        }

        if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $target) === 1 || str_starts_with($target, '/')) {
            return "use a relative link {$target}";
        }

        [$path, $fragment] = array_pad(explode('#', $target, 2), 2, null);
        $path = rawurldecode((string) preg_replace('~\?.*$~', '', (string) $path));

        if ($path === '') {
            $relative = $file;
        } else {
            $relative = self::resolve(dirname($file), $path);

            if ($relative === null) {
                return "broken link {$target}";
            }
        }

        $absolute = $relative === '' ? $root : $root.'/'.$relative;

        if (! file_exists($absolute)) {
            return "broken link {$target}";
        }

        if ($development && ! PublicTree::isPublic($root, $relative)) {
            return "links outside the public tree {$target}";
        }

        if ($fragment === null || $fragment === '' || is_dir($absolute)) {
            return null;
        }

        $fragment = rawurldecode($fragment);

        if (str_ends_with(strtolower($relative), '.md')) {
            $anchors = self::anchors($absolute);

            return in_array($fragment, $anchors, true) || in_array(mb_strtolower($fragment), $anchors, true)
                ? null
                : "missing anchor #{$fragment} in {$relative}";
        }

        if (preg_match('~^L(\d+)(?:-L(\d+))?$~', $fragment, $lines) === 1) {
            $count = count(preg_split('~\R~', rtrim((string) file_get_contents($absolute), "\r\n")) ?: []);

            if (max((int) $lines[1], (int) ($lines[2] ?? 0)) > $count) {
                return "missing anchor #{$fragment} in {$relative} ({$count} lines)";
            }
        }

        return null;
    }

    /**
     * Resolves a relative path against a repo-relative directory; null when it
     * leaves the root.
     */
    private static function resolve(string $directory, string $path): ?string
    {
        $parts = $directory === '.' ? [] : explode('/', $directory);

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }

                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * @param  list<string>  $argv
     */
    public static function main(array $argv): int
    {
        $root = getcwd() ?: '.';

        foreach (array_slice($argv, 1) as $argument) {
            if (str_starts_with($argument, '--root=')) {
                $root = substr($argument, 7);
            } else {
                fwrite(STDERR, "unknown option {$argument}\nusage: php check-docs.php [--root=DIR]\n");

                return 2;
            }
        }

        if (! is_dir($root)) {
            fwrite(STDERR, "no such root directory: {$root}\n");

            return 2;
        }

        $root = (string) realpath($root);

        try {
            $files = self::markdownFiles($root);
            $findings = self::scan($root);
        } catch (InvalidArgumentException $exception) {
            fwrite(STDERR, $exception->getMessage()."\n");

            return 2;
        }

        foreach ($findings as $finding) {
            echo $finding, PHP_EOL;
        }

        echo count($files), ' markdown files, ', count($findings), ' findings', PHP_EOL;

        return $findings === [] ? 0 : 1;
    }
}

exit(DocsCheck::main($argv));
