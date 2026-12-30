<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use LaravelAwsOps\Tests\Support\PackageFiles;

it('declares name, licence and PSR-4 roots', function (): void {
    $manifest = PackageFiles::composer();

    expect($manifest['name'])->toBe('henriksan/laravel-awsops')
        ->and($manifest['license'])->toBe('MIT')
        ->and($manifest['autoload']['psr-4']['LaravelAwsOps\\'])->toBe('src/')
        ->and($manifest['autoload-dev']['psr-4']['LaravelAwsOps\\Tests\\'])->toBe('tests/');
});

it('requires PHP ^8.6, ext-sodium, Laravel 13, Filament 5 and brick/math only', function (): void {
    $require = PackageFiles::composer()['require'];
    $keys = array_keys($require);
    sort($keys);

    expect($keys)->toBe(['brick/math', 'ext-sodium', 'filament/filament', 'laravel/framework', 'php'])
        ->and($require['php'])->toBe('^8.6')
        ->and(PackageFiles::majors($require['filament/filament']))->toBe([5])
        ->and($require['ext-sodium'])->toBe('*')
        ->and(PackageFiles::majors($require['laravel/framework']))->toBe([13]);
});

it('refuses Livewire with the remote code execution hole (GHSA-cj62-77f8-5j8p)', function (): void {
    expect(PackageFiles::composer()['conflict'] ?? [])->toBe(['livewire/livewire' => '<4.4.14']);
});

it('requires Filament for every install, not as a suggestion or a dev dependency', function (): void {
    $manifest = PackageFiles::composer();

    expect($manifest['require'])->toHaveKey('filament/filament')
        ->and($manifest['suggest'])->not->toHaveKey('filament/filament')
        ->and($manifest['require-dev'])->not->toHaveKey('filament/filament');
});

it('keeps the AWS SDK a suggestion for installs and a dev dependency only', function (): void {
    $manifest = PackageFiles::composer();

    expect($manifest['suggest']['aws/aws-sdk-php'])->toContain('^3')->toContain('console')
        ->and($manifest['require'])->not->toHaveKey('aws/aws-sdk-php')
        ->and(PackageFiles::majors($manifest['require-dev']['aws/aws-sdk-php']))->toBe([3]);
});

it('keeps Fortify optional', function (): void {
    $manifest = PackageFiles::composer();

    expect($manifest['require-dev']['laravel/fortify'])->toStartWith('^1.40')
        ->and($manifest['suggest']['laravel/fortify'])->toContain('^1.40')
        ->and($manifest['require'])->not->toHaveKey('laravel/fortify');
});

it('installs the AWS SDK for development only', function (): void {
    $require = PackageFiles::composer()['require'];

    expect(InstalledVersions::isInstalled('filament/filament'))->toBeTrue()
        ->and(InstalledVersions::isInstalled('aws/aws-sdk-php'))->toBeTrue()
        ->and($require)->not->toHaveKey('aws/aws-sdk-php');
});

it('registers the provider for discovery', function (): void {
    expect(PackageFiles::composer()['extra']['laravel']['providers'])->toBe(['LaravelAwsOps\\OpsServiceProvider']);
});

it('publishes no author e-mail', function (): void {
    foreach (PackageFiles::composer()['authors'] as $author) {
        expect($author)->not->toHaveKey('email');
    }
});

it('pins the dev toolchain', function (): void {
    $requireDev = PackageFiles::composer()['require-dev'];

    expect($requireDev['pestphp/pest'])->toStartWith('^5')
        ->and(PackageFiles::majors($requireDev['orchestra/testbench']))->toBe([11])
        ->and($requireDev)->toHaveKeys(['larastan/larastan', 'laravel/pint', 'rector/rector']);
});

it('runs the CI matrix over PHP 8.6 and Laravel 13', function (): void {
    $matrix = PackageFiles::ciWorkflow()['jobs']['tests']['strategy']['matrix'];

    expect($matrix['php'])->toBe(['8.6'])
        ->and($matrix['laravel'])->toBe(['13.*'])
        ->and($matrix['include'])->toBe([
            ['laravel' => '13.*', 'testbench' => '11.*'],
        ]);
});

it('never rewrites composer.json in CI', function (): void {
    foreach (PackageFiles::allRunStrings() as $run) {
        expect($run)->not->toContain('composer require');
    }

    expect(PackageFiles::stepIndex([
        '--with "laravel/framework:${{ matrix.laravel }}"',
        '--with "orchestra/testbench:${{ matrix.testbench }}"',
    ]))->toBeGreaterThanOrEqual(0);
});

it('verifies the matrix install before testing', function (): void {
    $install = PackageFiles::stepIndex([
        '--with "laravel/framework:${{ matrix.laravel }}"',
        '--with "orchestra/testbench:${{ matrix.testbench }}"',
    ]);
    $verify = PackageFiles::stepIndex([
        'git diff --exit-code -- composer.json',
        'Composer\InstalledVersions::getVersion("laravel/framework")',
        'matrix.testbench',
    ]);
    $pest = PackageFiles::stepIndex(['vendor/bin/pest']);

    expect($install)->toBeGreaterThanOrEqual(0)
        ->and($verify)->toBeGreaterThan($install)
        ->and($verify)->toBeLessThan($pest);
});

it('keeps every matrix pin inside the declared support', function (): void {
    $manifest = PackageFiles::composer();
    $testbenchMajors = PackageFiles::majors($manifest['require-dev']['orchestra/testbench']);
    $laravelMajors = PackageFiles::majors($manifest['require']['laravel/framework']);

    foreach (PackageFiles::ciWorkflow()['jobs']['tests']['strategy']['matrix']['include'] as $entry) {
        expect($testbenchMajors)->toContain(PackageFiles::leadingMajor((string) $entry['testbench']))
            ->and($laravelMajors)->toContain(PackageFiles::leadingMajor((string) $entry['laravel']));
    }
});

it('runs on a supported Laravel and Testbench pair', function (): void {
    $laravel = InstalledVersions::getVersion('laravel/framework');
    $testbench = InstalledVersions::getVersion('orchestra/testbench');

    expect($laravel)->not->toBeNull()
        ->and($testbench)->not->toBeNull();

    $pair = [PackageFiles::leadingMajor((string) $laravel), PackageFiles::leadingMajor((string) $testbench)];

    expect([[12, 10], [13, 11]])->toContain($pair)
        ->and(PackageFiles::majors(PackageFiles::composer()['require']['laravel/framework']))->toContain($pair[0]);
});

it('runs pest, phpstan and pint --test in CI', function (): void {
    $runs = implode("\n", PackageFiles::allRunStrings());

    expect($runs)->toContain('vendor/bin/pest')
        ->toContain('vendor/bin/phpstan analyse')
        ->toContain('vendor/bin/pint --test');
});

it('gives the CI token read-only access', function (): void {
    expect(PackageFiles::ciWorkflow()['permissions'])->toBe(['contents' => 'read']);
});

it('runs PHPStan at level 8 with Larastan', function (): void {
    $neon = (string) file_get_contents(PackageFiles::path('phpstan.neon.dist'));

    expect($neon)->toContain('level: 8')
        ->toContain('larastan/larastan/extension.neon');
});

it('enforces strict types with Pint', function (): void {
    /** @var array<string, mixed> $pint */
    $pint = json_decode((string) file_get_contents(PackageFiles::path('pint.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($pint['preset'])->toBe('laravel')
        ->and($pint['rules']['declare_strict_types'])->toBeTrue();
});

it('is MIT licensed', function (): void {
    $licence = (string) file_get_contents(PackageFiles::path('LICENSE'));

    expect($licence)->toStartWith('MIT License')
        ->toContain('Permission is hereby granted, free of charge');
});

it('parses constraint majors', function (): void {
    expect(PackageFiles::majors('^12.0|^13.0'))->toBe([12, 13])
        ->and(PackageFiles::majors('^8.3'))->toBe([8])
        ->and(PackageFiles::majors('~1.0'))->toBe([])
        ->and(PackageFiles::leadingMajor('v13.45.0'))->toBe(13)
        ->and(PackageFiles::leadingMajor('12.75.0'))->toBe(12)
        ->and(PackageFiles::leadingMajor('dev-main'))->toBe(-1);
});

it('lists package PHP files', function (): void {
    $files = PackageFiles::phpFiles(['src']);
    $sorted = $files;
    sort($sorted);

    expect($files)->toContain(PackageFiles::path('src/OpsServiceProvider.php'))
        ->and($files)->toBe($sorted)
        ->and(PackageFiles::phpFiles(['does-not-exist']))->toBe([]);

    foreach ($files as $file) {
        expect($file)->toEndWith('.php');
    }
});

it('configures Rector without deprecated options', function (): void {
    $rector = (string) file_get_contents(PackageFiles::path('rector.php'));

    expect($rector)->not->toContain('earlyReturn')
        ->toContain('deadCode: true')
        ->toContain('codeQuality: true')
        ->toContain('typeDeclarations: true');
});

it('keeps Nightwatch and the NightOwl fork out of require', function (): void {
    $require = PackageFiles::composer()['require'];

    expect($require)->not->toHaveKey('laravel/nightwatch')
        ->and($require)->not->toHaveKey('nightowl/agent');
});

it('suggests both for telemetry and installs them for development only', function (): void {
    $manifest = PackageFiles::composer();

    expect($manifest['suggest']['laravel/nightwatch'])->toContain('^1.26')->toContain('Telemetry')
        ->and($manifest['suggest']['nightowl/agent'])->toContain('2.4.8')->toContain('henriksan/nightowl-agent')
        ->and(PackageFiles::majors($manifest['require-dev']['laravel/nightwatch']))->toBe([1])
        ->and($manifest['require-dev']['nightowl/agent'])->toBe('2.4.8')
        ->and(InstalledVersions::isInstalled('laravel/nightwatch'))->toBeTrue()
        ->and(InstalledVersions::isInstalled('nightowl/agent'))->toBeTrue();
});

it('takes the NightOwl writer from the pinned fork, unchanged', function (): void {
    expect(PackageFiles::composer()['repositories'])
        ->toContain(['type' => 'vcs', 'url' => 'https://github.com/henriksan/nightowl-agent', 'no-api' => true]);

    $entries = array_values(array_filter(
        PackageFiles::composerLock()['packages-dev'],
        static fn (array $package): bool => $package['name'] === 'nightowl/agent',
    ));

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['version'])->toBe('v2.4.8')
        ->and($entries[0]['source']['url'])->toContain('henriksan/nightowl-agent')
        ->and($entries[0]['source']['reference'])->toBe('3af8546527ba29bd49264c61a8e24cc07290414a');
});

it('gives the contract tests PostgreSQL in CI', function (): void {
    $job = PackageFiles::ciWorkflow()['jobs']['tests'];

    $setupPhp = array_values(array_filter(
        $job['steps'],
        static fn (array $step): bool => str_starts_with((string) ($step['uses'] ?? ''), 'shivammathur/setup-php'),
    ));
    $tests = array_values(array_filter(
        $job['steps'],
        static fn (array $step): bool => ($step['name'] ?? null) === 'Tests',
    ));

    expect($job['services']['postgres']['image'])->toStartWith('postgres:')
        ->and($setupPhp)->toHaveCount(1)
        ->and(array_map('trim', explode(',', (string) $setupPhp[0]['with']['extensions'])))->toContain('pdo_pgsql')
        ->and($tests)->toHaveCount(1)
        ->and((string) ($tests[0]['env']['OPS_TEST_PGSQL_DATABASE'] ?? ''))->not->toBe('');
});

it('enables in every CI job that installs Composer dependencies each ext-* the telemetry dev packages require', function (): void {
    $required = [];
    foreach (['vendor/nightowl/agent/composer.json', 'vendor/laravel/nightwatch/composer.json'] as $manifest) {
        $package = json_decode((string) file_get_contents(PackageFiles::path($manifest)), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($package['require'] ?? []) as $name) {
            if (str_starts_with((string) $name, 'ext-')) {
                $required[] = strtolower(substr((string) $name, 4));
            }
        }
    }
    $required = array_values(array_unique($required));

    $jobs = PackageFiles::installingJobs();
    $ids = array_keys($jobs);
    sort($ids);

    expect($required)->not->toBeEmpty()->toContain('pdo_pgsql')->toContain('pdo_sqlite')
        ->and($ids)->toBe(['style', 'tests']);

    foreach ($jobs as $id => $job) {
        expect(PackageFiles::missingExtensions($job, $required))->toBe([], "job {$id}");
    }
});

it('reports a job without an extensions input as missing them', function (): void {
    $job = ['steps' => [['uses' => 'shivammathur/setup-php@v2', 'with' => ['php-version' => '8.4']]]];

    expect(PackageFiles::missingExtensions($job, ['pdo_pgsql', 'pdo_sqlite']))->toBe(['pdo_pgsql', 'pdo_sqlite']);
});
