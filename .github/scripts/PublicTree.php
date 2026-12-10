<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tools;

use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The public tree: the files the open-source release holds. Dependency-free
 * (no Composer autoload), so CI runs the checks with a bare `php`.
 *
 * In the development repository, release/export-paths.txt lists the public
 * paths and everything else is private. Without that file (the public
 * repository, an export) every file is public.
 */
final class PublicTree
{
    public const string AllowListPath = 'release/export-paths.txt';

    private const array BinaryExtensions = ['png', 'jpg', 'jpeg', 'gif', 'ico', 'webp', 'woff', 'woff2', 'ttf', 'eot', 'pdf', 'zip', 'gz'];

    private const array SkippedDirectories = ['.git', 'vendor', 'node_modules'];

    /** @var array<string, list<string>> */
    private static array $files = [];

    /**
     * Repo-relative paths of the public tree's files, sorted.
     *
     * @return list<string>
     */
    public static function files(string $root): array
    {
        $root = rtrim($root, '/');

        if (isset(self::$files[$root])) {
            return self::$files[$root];
        }

        $allowList = self::allowList($root);
        $files = [];

        foreach (self::enumerate($root) as $path) {
            $absolute = $root.'/'.$path;

            if (is_link($absolute) || ! is_file($absolute)) {
                continue;
            }

            if ($allowList === null || self::allowed($allowList, $path)) {
                $files[] = $path;
            }
        }

        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);

        return self::$files[$root] = $files;
    }

    /**
     * The entries of release/export-paths.txt, or null without one. A
     * directory entry ends in '/'.
     *
     * @return list<string>|null
     */
    public static function allowList(string $root): ?array
    {
        $file = rtrim($root, '/').'/'.self::AllowListPath;

        if (! is_file($file)) {
            return null;
        }

        $entries = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            $entry = trim($line);

            if ($entry === '' || str_starts_with($entry, '#')) {
                continue;
            }

            if (str_starts_with($entry, '/') || preg_match('~^[A-Za-z]:~', $entry) === 1
                || in_array('..', explode('/', $entry), true) || strpbrk($entry, '*?[]{}') !== false) {
                throw new InvalidArgumentException(self::AllowListPath.' line '.($number + 1).': entries are plain repo-relative paths (no leading /, .., or globs)');
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Whether a repo-relative file or directory is public. A directory is
     * public when it holds at least one public file.
     */
    public static function isPublic(string $root, string $relativePathOrDir): bool
    {
        $root = rtrim($root, '/');
        $path = trim($relativePathOrDir, '/');

        if ($path === '' || $path === '.') {
            return true;
        }

        if (is_dir($root.'/'.$path)) {
            foreach (self::files($root) as $file) {
                if (str_starts_with($file, $path.'/')) {
                    return true;
                }
            }

            return false;
        }

        $allowList = self::allowList($root);

        return $allowList === null || self::allowed($allowList, $path);
    }

    public static function isText(string $absolutePath): bool
    {
        if (in_array(strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)), self::BinaryExtensions, true)) {
            return false;
        }

        $handle = @fopen($absolutePath, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = (string) fread($handle, 8192);
        fclose($handle);

        return ! str_contains($head, "\0");
    }

    /**
     * @param  list<string>  $allowList
     */
    private static function allowed(array $allowList, string $path): bool
    {
        foreach ($allowList as $entry) {
            if (str_ends_with($entry, '/') ? str_starts_with($path, $entry) : $path === $entry) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function enumerate(string $root): array
    {
        if (! is_dir($root)) {
            throw new InvalidArgumentException("no such directory: {$root}");
        }

        if (file_exists($root.'/.git')) {
            $output = self::git($root, ['ls-files', '-z', '--cached', '--others', '--exclude-standard']);

            if ($output !== null) {
                return array_values(array_filter(explode("\0", $output), static fn (string $path): bool => $path !== ''));
            }
        }

        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), self::SkippedDirectories, true)),
        );

        $paths = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($directories) as $file) {
            $paths[] = substr($file->getPathname(), strlen($root) + 1);
        }

        return $paths;
    }

    /**
     * Runs git in the repository; null when it fails.
     *
     * @param  list<string>  $arguments
     */
    public static function git(string $root, array $arguments): ?string
    {
        $process = proc_open(
            array_merge(['git', '-C', $root], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 ? $output : null;
    }
}
