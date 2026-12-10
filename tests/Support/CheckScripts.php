<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Runs the repository's dependency-free check scripts (.github/scripts,
 * release/export.php) the way CI does — a bare `php` — and builds throwaway
 * trees for them.
 */
final class CheckScripts
{
    /**
     * @param  string  $script  repo-relative path of the script
     * @param  list<string>  $args
     * @return array{exit: int, output: string} stdout and stderr together
     */
    public static function run(string $script, array $args = [], ?string $cwd = null): array
    {
        $process = proc_open(
            [PHP_BINARY, PackageFiles::path($script), ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $cwd ?? PackageFiles::root(),
        );

        if (! is_resource($process)) {
            throw new RuntimeException("cannot run {$script}");
        }

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    /**
     * A temporary directory holding the given files (relative path => contents),
     * removed when the test process ends.
     *
     * @param  array<string, string>  $files
     */
    public static function tree(array $files): string
    {
        $root = self::emptyDir();

        foreach ($files as $path => $contents) {
            $absolute = $root.'/'.$path;

            if (! is_dir(dirname($absolute))) {
                mkdir(dirname($absolute), 0777, true);
            }

            file_put_contents($absolute, $contents);
        }

        return $root;
    }

    /**
     * A path for a directory that does not exist yet, removed when the test
     * process ends.
     */
    public static function freshPath(): string
    {
        $path = self::emptyDir();
        rmdir($path);

        return $path;
    }

    private static function emptyDir(): string
    {
        $root = sys_get_temp_dir().'/awsops-check-'.bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $root = (string) realpath($root);

        register_shutdown_function(static function () use ($root): void {
            self::remove($root);
        });

        return $root;
    }

    private static function remove(string $path): void
    {
        if (! file_exists($path)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $item */
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
