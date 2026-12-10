<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the package's own files for tests. Static methods on a namespaced class,
 * so no test file declares global functions that could collide.
 */
final class PackageFiles
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function path(string $relative): string
    {
        return self::root().'/'.$relative;
    }

    /**
     * @return array<string, mixed>
     */
    public static function composer(): array
    {
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents(self::path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    public static function composerLock(): array
    {
        /** @var array<string, mixed> $lock */
        $lock = json_decode((string) file_get_contents(self::path('composer.lock')), true, 512, JSON_THROW_ON_ERROR);

        return $lock;
    }

    /**
     * @return array<string, mixed>
     */
    public static function ciWorkflow(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::path('.github/workflows/ci.yml'));

        return $workflow;
    }

    /**
     * Every major version a constraint allows, e.g. '^12.0|^13.0' => [12, 13].
     *
     * @return list<int>
     */
    public static function majors(string $constraint): array
    {
        preg_match_all('/\^(\d+)/', $constraint, $matches);

        return array_map('intval', $matches[1]);
    }

    public static function leadingMajor(string $version): int
    {
        preg_match('/^v?(\d+)/', $version, $match);

        return (int) ($match[1] ?? -1);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function testsJobSteps(): array
    {
        return array_values(self::ciWorkflow()['jobs']['tests']['steps']);
    }

    /**
     * Index of the first tests-job step whose run contains every needle, or -1.
     *
     * @param  list<string>  $needles
     */
    public static function stepIndex(array $needles): int
    {
        foreach (self::testsJobSteps() as $index => $step) {
            $run = (string) ($step['run'] ?? '');
            $all = true;
            foreach ($needles as $needle) {
                if (! str_contains($run, $needle)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * @return list<string>
     */
    public static function allRunStrings(): array
    {
        $runs = [];
        foreach (self::ciWorkflow()['jobs'] as $job) {
            foreach ($job['steps'] as $step) {
                if (isset($step['run'])) {
                    $runs[] = (string) $step['run'];
                }
            }
        }

        return $runs;
    }

    /**
     * Trimmed, lower-cased entries of the job's setup-php `with.extensions`; [] without one.
     *
     * @param  array<string, mixed>  $job
     * @return list<string>
     */
    public static function setupPhpExtensions(array $job): array
    {
        $extensions = [];
        foreach ($job['steps'] ?? [] as $step) {
            if (! str_starts_with((string) ($step['uses'] ?? ''), 'shivammathur/setup-php')) {
                continue;
            }
            foreach (explode(',', (string) ($step['with']['extensions'] ?? '')) as $entry) {
                $entry = strtolower(trim($entry));
                if ($entry !== '') {
                    $extensions[] = $entry;
                }
            }
        }

        return $extensions;
    }

    /**
     * The jobs that install **this package's** dependencies: CI jobs with a run
     * step that runs composer update or composer install in the repository
     * root, keyed by job id. A step's effective working directory is its own
     * working-directory, else the job's defaults.run.working-directory, else
     * '.'; only '', '.' and './' count (examples/fresh-app installs an app,
     * not the package).
     *
     * @param  array<string, mixed>|null  $workflow  defaults to ci.yml
     * @return array<string, array<string, mixed>>
     */
    public static function installingJobs(?array $workflow = null): array
    {
        $jobs = [];
        foreach (($workflow ?? self::ciWorkflow())['jobs'] as $id => $job) {
            $default = $job['defaults']['run']['working-directory'] ?? '.';
            foreach ($job['steps'] ?? [] as $step) {
                $run = (string) ($step['run'] ?? '');
                $directory = trim((string) ($step['working-directory'] ?? $default));
                if (! in_array($directory, ['', '.', './'], true)) {
                    continue;
                }
                if (str_contains($run, 'composer update') || str_contains($run, 'composer install')) {
                    $jobs[(string) $id] = $job;
                    break;
                }
            }
        }

        return $jobs;
    }

    /**
     * The required extensions the job's setup-php step does not enable, in the given order.
     *
     * @param  array<string, mixed>  $job
     * @param  list<string>  $required
     * @return list<string>
     */
    public static function missingExtensions(array $job, array $required): array
    {
        $enabled = self::setupPhpExtensions($job);

        return array_values(array_filter(
            $required,
            static fn (string $extension): bool => ! in_array(strtolower($extension), $enabled, true),
        ));
    }

    /**
     * Every *.php file under the given package directories, sorted; missing directories are skipped.
     *
     * @param  list<string>  $directories
     * @return list<string>
     */
    public static function phpFiles(array $directories): array
    {
        $root = self::root();
        $files = [];

        foreach ($directories as $directory) {
            if (! is_dir($root.'/'.$directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The files whose contents match the pattern.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function matching(array $files, string $pattern): array
    {
        return array_values(array_filter(
            $files,
            static fn (string $file): bool => preg_match($pattern, (string) file_get_contents($file)) === 1,
        ));
    }
}
