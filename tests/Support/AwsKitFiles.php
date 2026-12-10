<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Composer\Semver\Semver;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * Reads the AWS kit's stubs (stubs/aws) and runs its shell scripts for tests.
 */
final class AwsKitFiles
{
    public static function stub(string $relative): string
    {
        return (string) file_get_contents(PackageFiles::path('stubs/aws/'.$relative));
    }

    /**
     * Package-relative paths of every file under stubs/aws, sorted.
     *
     * @return list<string>
     */
    public static function allStubFiles(): array
    {
        $root = PackageFiles::root();
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root.'/stubs/aws', FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Runs a script with sh. A process killed by a signal reports 128 + the signal.
     *
     * @param  array<string, string|false>  $env  false unsets a variable
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    public static function runShell(string $script, array $env, string $cwd, ?int $timeout = 20): array
    {
        $process = new Process(['sh', '-c', $script], $cwd, $env, null, $timeout === null ? null : (float) $timeout);

        try {
            $exit = (int) $process->run();
        } catch (ProcessSignaledException $e) {
            // Killed by a signal (BusyBox timeout re-raises it): the shell's 128 + signal.
            $exit = 128 + $e->getSignal();
        }

        return [$exit, $process->getOutput(), $process->getErrorOutput()];
    }

    /**
     * Skips the test when a binary is missing.
     *
     * @param  list<string>  $binaries
     */
    public static function requireBinaries(array $binaries): void
    {
        $missing = array_values(array_filter(
            $binaries,
            static fn (string $binary): bool => trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null')) === '',
        ));

        if ($missing !== []) {
            test()->markTestSkipped('Missing binaries: '.implode(', ', $missing));
        }
    }

    /**
     * The independent oracle (test-only, composer/semver is a dev dependency):
     * whether Composer lets the constraint run on the newest patches of $minor.
     */
    public static function semverAllows(string $constraint, string $minor): bool
    {
        return Semver::satisfies($minor.'.999', $constraint);
    }
}
