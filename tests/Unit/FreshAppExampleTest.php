<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\PackageFiles;

$example = 'examples/fresh-app';

/** The package paths CI stages into the app's path repository. */
$stagedPaths = ['composer.json', 'LICENSE', 'config', 'database', 'resources', 'routes', 'src', 'stubs', 'terraform'];

/** The same pattern AwsKitStubsTest holds the stubs to: no account id but the documented fake. */
$internal = '/\b\d{12}\b/';

/** @return list<array<string, mixed>> */
$jobSteps = static fn (string $job): array => array_values(PackageFiles::ciWorkflow()['jobs'][$job]['steps']);

/** @param list<array<string, mixed>> $steps */
$indexOf = static function (array $steps, callable $matches): int {
    foreach ($steps as $index => $step) {
        if ($matches($step)) {
            return $index;
        }
    }

    return -1;
};

$runContains = static fn (string ...$needles): Closure => static function (array $step) use ($needles): bool {
    foreach ($needles as $needle) {
        if (! str_contains((string) ($step['run'] ?? ''), $needle)) {
            return false;
        }
    }

    return true;
};

/** @return array<string, mixed> */
$exampleComposer = static fn (): array => json_decode((string) file_get_contents(PackageFiles::path($example.'/composer.json')), true, 512, JSON_THROW_ON_ERROR);

it('is a Laravel app requiring the package and Octane from the staged path', function () use ($exampleComposer): void {
    $composer = $exampleComposer();

    expect($composer['require'])->toHaveKey('laravel/framework')
        ->toHaveKey('laravel/octane')
        ->and($composer['require']['henriksan/laravel-awsops'] ?? null)->toBe('dev-main')
        ->and($composer['repositories'])->toHaveCount(1)
        ->and($composer['repositories'][0]['type'])->toBe('path')
        ->and($composer['repositories'][0]['url'])->toBe('packages/laravel-awsops')
        ->and($composer['repositories'][0]['options']['symlink'])->toBeFalse()
        ->and((string) $composer['config']['platform']['php'])->toMatch('/^8\.4\.\d+$/');
});

it('commits no secrets, dependencies or generated files', function () use ($example): void {
    foreach (['.env', 'vendor', 'node_modules', 'packages', 'composer.lock', 'auth.json', 'aws/terraform/.terraform', 'database/database.sqlite'] as $path) {
        expect(file_exists(PackageFiles::path($example.'/'.$path)))->toBeFalse("{$example}/{$path}");
    }

    $ignored = array_map('trim', file(PackageFiles::path($example.'/.gitignore')) ?: []);

    expect($ignored)->toContain('/packages/')->toContain('/composer.lock');
});

it('holds no placeholder and no account id', function () use ($example, $internal): void {
    $root = PackageFiles::path($example);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), ['vendor', 'node_modules', 'packages', '.terraform'], true)),
    ));

    $count = 0;
    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        $text = str_replace('123456789012', '', (string) file_get_contents($file->getPathname()));
        $count++;

        expect($text)->not->toContain('__AWSOPS_', $relative)
            ->and(preg_match($internal, $text, $match))->toBe(0, $relative.': '.($match[0] ?? ''));
    }

    expect($count)->toBeGreaterThan(70);
});

it('stages only the package paths into the app', function () use ($jobSteps, $stagedPaths): void {
    $stage = array_values(array_filter($jobSteps('fresh-app'), static fn (array $step): bool => ($step['name'] ?? '') === 'Stage the package'));

    expect($stage)->toHaveCount(1)
        ->and(preg_match('/git archive HEAD ([^|]+)\|/', (string) $stage[0]['run'], $match))->toBe(1);

    $paths = preg_split('/\s+/', trim($match[1])) ?: [];

    expect($paths)->toBe($stagedPaths)->toContain('src')->toContain('stubs');

    foreach ($paths as $path) {
        expect(file_exists(PackageFiles::path($path)))->toBeTrue($path);
    }
});

it('re-scaffolds the example in CI with no diff', function () use ($jobSteps, $indexOf, $runContains): void {
    $steps = $jobSteps('fresh-app');

    $stage = $indexOf($steps, $runContains('git archive HEAD'));
    $install = $indexOf($steps, $runContains('composer update'));
    $scaffold = $indexOf($steps, $runContains('ops:aws:scaffold --force --name=fresh-app --region=eu-west-1', 'git status --porcelain'));
    $build = $indexOf($steps, static fn (array $step): bool => str_starts_with((string) ($step['uses'] ?? ''), 'docker/build-push-action'));
    $smoke = $indexOf($steps, $runContains('CONTAINER_ROLE=web', '/up', 'public/frankenphp-worker.php'));
    $php = $indexOf($steps, static fn (array $step): bool => str_starts_with((string) ($step['uses'] ?? ''), 'shivammathur/setup-php'));

    expect($stage)->toBeGreaterThanOrEqual(0)
        ->and($install)->toBeGreaterThan($stage)
        ->and($scaffold)->toBeGreaterThan($install)
        ->and($build)->toBeGreaterThan($scaffold)
        ->and($smoke)->toBeGreaterThan($build)
        ->and($steps[$build]['with']['context'])->toBe('examples/fresh-app')
        ->and($steps[$build]['with']['load'])->toBeTrue()
        ->and($steps[$build]['with']['push'])->toBeFalse()
        ->and($php)->toBeGreaterThanOrEqual(0)
        ->and((string) $steps[$php]['with']['php-version'])->toContain('steps.php.outputs.version');
});

it("checks the fresh app's Terraform root in CI", function () use ($jobSteps, $indexOf, $runContains): void {
    $steps = $jobSteps('terraform');

    expect($indexOf($steps, $runContains('terraform fmt -check -recursive stubs/aws/terraform')))->toBeGreaterThanOrEqual(0)
        ->and($indexOf($steps, $runContains('terraform fmt -check -recursive examples/fresh-app/aws/terraform')))->toBeGreaterThanOrEqual(0);

    $root = $indexOf($steps, static fn (array $step): bool => ($step['working-directory'] ?? '') === 'examples/fresh-app/aws/terraform');
    $staging = $indexOf($steps, $runContains('git archive HEAD terraform', 'examples/fresh-app/vendor/henriksan/laravel-awsops'));

    expect($root)->toBeGreaterThanOrEqual(0)
        ->and($staging)->toBeGreaterThanOrEqual(0)
        ->and($staging)->toBeLessThan($root);

    foreach (['terraform init -backend=false', 'terraform validate', 'tflint --config=', 'terraform test'] as $command) {
        expect((string) $steps[$root]['run'])->toContain($command);
    }
});

it("lints the example's workflows", function () use ($jobSteps): void {
    $runs = implode("\n", array_map(static fn (array $step): string => (string) ($step['run'] ?? ''), $jobSteps('actionlint')));

    expect($runs)->toContain('examples/fresh-app/.github/workflows/*.yml');
});

it('keeps Composer out of the Terraform and lint jobs', function () use ($jobSteps): void {
    foreach (['terraform', 'actionlint'] as $job) {
        foreach ($jobSteps($job) as $step) {
            expect((string) ($step['run'] ?? ''))->not->toContain('composer', $job);
        }
    }
});

it('counts only root installs as the package\'s', function (): void {
    $workflow = ['jobs' => [
        'app-defaults' => [
            'defaults' => ['run' => ['working-directory' => 'examples/x']],
            'steps' => [['run' => 'composer update']],
        ],
        'app-step' => ['steps' => [['working-directory' => 'examples/x', 'run' => 'composer install']]],
        'root' => ['steps' => [['run' => 'composer install --no-interaction']]],
        'root-override' => [
            'defaults' => ['run' => ['working-directory' => 'examples/x']],
            'steps' => [['working-directory' => '.', 'run' => 'composer update']],
        ],
    ]];

    $ids = array_keys(PackageFiles::installingJobs($workflow));
    $ci = array_keys(PackageFiles::installingJobs());
    sort($ci);

    expect($ids)->toBe(['root', 'root-override'])
        ->and($ci)->toBe(['style', 'tests']);
});

it('leaves the example out of the dist but ships stubs and terraform', function (): void {
    $lines = array_map('trim', file(PackageFiles::path('.gitattributes')) ?: []);

    expect($lines)->toContain('/examples export-ignore');

    foreach ($lines as $line) {
        if (str_contains($line, 'export-ignore')) {
            expect($line)->not->toMatch('/^\/?(stubs|terraform)\b/', $line);
        }
    }
});

it('keeps pint off the example', function (): void {
    $pint = json_decode((string) file_get_contents(PackageFiles::path('pint.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($pint['exclude'] ?? [])->toContain('examples');
});
