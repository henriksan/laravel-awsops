<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the scaffolded GitHub workflows (stubs/aws/workflows) and runs their
 * steps' scripts the way GitHub does (bash -eo pipefail), with fake
 * commands and an isolated git, for behavioural tests.
 */
final class WorkflowScripts
{
    public const array Workflows = ['aws-build.yml', 'aws-deploy.yml', 'aws-artisan.yml', 'aws-infra.yml', 'aws-db-dump.yml'];

    public const string DeployGate = "steps.newest.outputs.go == 'true' && steps.ready.outputs.go == 'true'";

    public const string MigrationA = 'database/migrations/2025_01_01_000000_a.php';

    /**
     * Every `uses` of a workflow's steps.
     *
     * @return list<string>
     */
    public static function workflowUses(string $file): array
    {
        return array_values(array_filter(array_map(
            static fn (array $step): ?string => is_string($step['uses'] ?? null) ? $step['uses'] : null,
            self::steps($file),
        )));
    }

    /** @return array<string, mixed> */
    public static function credentialsStep(string $file): array
    {
        foreach (self::steps($file) as $step) {
            if (str_starts_with((string) ($step['uses'] ?? ''), 'aws-actions/configure-aws-credentials@')) {
                return $step;
            }
        }

        test()->fail("{$file} assumes no role");

        throw new RuntimeException('unreachable');
    }

    public static function needsShell(): void
    {
        self::requireBinaries(['bash', 'git', 'jq', 'openssl', 'base64']);
    }

    public static function writeFile(string $path, string $contents): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    /**
     * A repository whose first commit (BASE) holds migration a.
     *
     * @return array{0: string, 1: string} the directory and BASE
     */
    public static function migrationsRepo(): array
    {
        $dir = self::tempDir('awsops-repo-');
        self::gitRepo($dir);
        self::writeFile($dir.'/'.self::MigrationA, "<?php // a\n");
        self::writeFile($dir.'/app/X.php', "<?php // x\n");

        return [$dir, self::commit($dir, 'base')];
    }

    /**
     * Runs aws-deploy.yml's migrations step.
     *
     * @param  array<string, string>  $extra
     * @return array{code: int, stdout: string, stderr: string, output: array<string, string>, summary: string}
     */
    public static function checkMigrations(string $dir, string $base, string $sha, array $extra = [], string $paths = 'database/migrations'): array
    {
        return self::run('aws-deploy.yml', 'migrations', array_merge(['BASE' => $base, 'SHA' => $sha, 'MIGRATIONS_PATHS' => $paths], $extra), $dir);
    }

    /** @return array{code: int, stdout: string, stderr: string, output: array<string, string>, summary: string} */
    public static function checkArtisan(string $arguments, string $timeout = '60', string $ref = 'refs/heads/main'): array
    {
        return self::run('aws-artisan.yml', 'command', ['ARGUMENTS' => $arguments, 'TIMEOUT' => $timeout, 'GITHUB_REF' => $ref], self::tempDir('awsops-cwd-'));
    }

    /** @return array{0: string, 1: string} the directory and mode.auto.tfvars */
    public static function modeRepo(): array
    {
        $dir = self::tempDir('awsops-mode-');
        self::gitRepo($dir);
        self::writeFile($dir.'/aws/terraform/mode.auto.tfvars', AwsKitFiles::stub('terraform/mode.auto.tfvars'));
        self::writeFile($dir.'/aws/terraform/infra-modes.json', (string) file_get_contents(PackageFiles::path('terraform/modules/laravel-fargate-app/infra-modes.json')));
        self::commit($dir, 'kit');

        return [$dir, $dir.'/aws/terraform/mode.auto.tfvars'];
    }

    /** @return array{code: int, stdout: string, stderr: string, output: array<string, string>, summary: string} */
    public static function switchMode(string $dir, string $mode, string $event = 'workflow_dispatch', string $ref = 'refs/heads/main'): array
    {
        return self::run('aws-infra.yml', 'mode', ['EVENT' => $event, 'MODE' => $mode, 'GITHUB_REF' => $ref], $dir.'/aws/terraform');
    }

    /** The base64 of a PEM made with openssl. */
    public static function opensslKey(string $dir, array $genpkey, bool $public = true): string
    {
        $private = $dir.'/key-'.bin2hex(random_bytes(3)).'.pem';
        (new Process(array_merge(['openssl', 'genpkey'], $genpkey, ['-out', $private])))->mustRun();

        if (! $public) {
            return base64_encode((string) file_get_contents($private));
        }

        $process = new Process(['openssl', 'pkey', '-in', $private, '-pubout']);
        $process->mustRun();

        return base64_encode($process->getOutput());
    }

    /**
     * @return array<string, mixed>
     */
    public static function workflow(string $file): array
    {
        /** @var array<string, mixed> $parsed */
        $parsed = Yaml::parseFile(PackageFiles::path('stubs/aws/workflows/'.$file));

        return $parsed;
    }

    /**
     * Every step of every job, in order.
     *
     * @return list<array<string, mixed>>
     */
    public static function steps(string $file): array
    {
        $steps = [];

        foreach (self::jobs($file) as $job) {
            foreach (is_array($job['steps'] ?? null) ? $job['steps'] : [] as $step) {
                if (is_array($step)) {
                    $steps[] = $step;
                }
            }
        }

        return $steps;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function jobs(string $file): array
    {
        $jobs = self::workflow($file)['jobs'] ?? [];

        /** @var array<string, array<string, mixed>> $jobs */
        return is_array($jobs) ? $jobs : [];
    }

    /**
     * The step with that id in any job; fails the test when it is missing.
     *
     * @return array<string, mixed>
     */
    public static function step(string $file, string $id): array
    {
        foreach (self::steps($file) as $step) {
            if (($step['id'] ?? null) === $id) {
                return $step;
            }
        }

        test()->fail("{$file} has no step with id {$id}");

        throw new RuntimeException('unreachable');
    }

    /** The index of the step with that id among all steps, or -1. */
    public static function index(string $file, string $id): int
    {
        foreach (self::steps($file) as $index => $step) {
            if (($step['id'] ?? null) === $id) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * Runs a step's script with bash -eo pipefail, as GitHub does. Only $env,
     * PATH and an isolated HOME and git config reach it.
     *
     * @param  array<string, string>  $env
     * @return array{code: int, stdout: string, stderr: string, output: array<string, string>, summary: string}
     */
    public static function run(string $file, string $id, array $env, string $cwd): array
    {
        $run = self::step($file, $id)['run'] ?? null;

        if (! is_string($run)) {
            test()->fail("{$file} step {$id} has no run script");
        }

        $temp = self::tempDir('awsops-step-');
        file_put_contents($temp.'/script.sh', (string) $run);
        touch($temp.'/output');
        touch($temp.'/summary');
        mkdir($temp.'/home');
        mkdir($temp.'/runner');

        $process = new Process(
            ['bash', '--noprofile', '--norc', '-eo', 'pipefail', $temp.'/script.sh'],
            $cwd,
            array_merge([
                'PATH' => (string) getenv('PATH'),
                'HOME' => $temp.'/home',
                'GIT_CONFIG_NOSYSTEM' => '1',
                'GIT_CONFIG_GLOBAL' => '/dev/null',
                'RUNNER_TEMP' => $temp.'/runner',
                'GITHUB_OUTPUT' => $temp.'/output',
                'GITHUB_STEP_SUMMARY' => $temp.'/summary',
            ], $env),
            null,
            60.0,
        );

        // Only the given variables: nothing of this process's environment leaks in.
        $process->setEnv(array_merge(
            array_fill_keys(array_keys(getenv()), false),
            $process->getEnv(),
        ));

        $code = (int) $process->run();

        $output = [];

        foreach (preg_split('/\R/', (string) file_get_contents($temp.'/output')) ?: [] as $line) {
            if ($line !== '' && str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $output[$key] = $value;
            }
        }

        $summary = (string) file_get_contents($temp.'/summary');
        self::remove($temp);

        return [
            'code' => $code,
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
            'output' => $output,
            'summary' => $summary,
        ];
    }

    /**
     * Writes executable fake commands into a temp directory. Each appends its
     * argv (one line, space-joined) and, when stdin is not a terminal and not
     * empty, a "stdin: <base64>" line to calls.log there, then runs its body.
     *
     * @param  array<string, string>  $scripts  command => bash body
     */
    public static function fakeBin(array $scripts): string
    {
        $dir = self::tempDir('awsops-bin-');
        touch($dir.'/calls.log');

        foreach ($scripts as $command => $body) {
            $log = escapeshellarg($dir.'/calls.log');
            $script = <<<BASH
                #!/usr/bin/env bash
                printf '%s %s\\n' {$command} "\$*" >> {$log}
                if [ ! -t 0 ]; then
                  stdin=\$(cat)
                  if [ -n "\$stdin" ]; then printf 'stdin: %s\\n' "\$(printf '%s' "\$stdin" | base64 -w0)" >> {$log}; fi
                fi
                {$body}

                BASH;
            file_put_contents($dir.'/'.$command, $script);
            chmod($dir.'/'.$command, 0755);
        }

        return $dir;
    }

    /**
     * The fake commands' calls, one per entry; stdin lines are attached to
     * the call before them.
     *
     * @return list<array{argv: string, stdin: string|null}>
     */
    public static function calls(string $bin): array
    {
        $calls = [];

        foreach (preg_split('/\n/', rtrim((string) file_get_contents($bin.'/calls.log'), "\n")) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, 'stdin: ') && $calls !== []) {
                $calls[count($calls) - 1]['stdin'] = (string) base64_decode(substr($line, 7), true);

                continue;
            }

            $calls[] = ['argv' => $line, 'stdin' => null];
        }

        return $calls;
    }

    /** A new repository on branch main, isolated from the user's git config. */
    public static function gitRepo(string $dir): void
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        self::git($dir, ['init', '--quiet', '-b', 'main']);
    }

    /**
     * Runs git in $dir without the user's config, hooks or signing.
     *
     * @param  list<string>  $args
     */
    public static function git(string $dir, array $args): string
    {
        $base = ['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];

        $process = new Process(array_merge($base, $args), $dir, [
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'HOME' => $dir,
        ]);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** Stages everything and commits; returns the new commit's SHA. */
    public static function commit(string $dir, string $message = 'change'): string
    {
        self::git($dir, ['add', '-A']);
        self::git($dir, ['commit', '--quiet', '--allow-empty', '-m', $message]);

        return self::git($dir, ['rev-parse', 'HEAD']);
    }

    /**
     * Skips the test when a binary is missing.
     *
     * @param  list<string>  $binaries
     */
    public static function requireBinaries(array $binaries): void
    {
        AwsKitFiles::requireBinaries($binaries);
    }

    public static function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(5));
        mkdir($dir, 0777, true);

        return $dir;
    }

    public static function remove(string $dir): void
    {
        if (is_dir($dir) && ! is_link($dir)) {
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }
}
