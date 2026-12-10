<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use Composer\InstalledVersions;
use LaravelAwsOps\Tests\Support\PackageFiles;

$shipped = ['src', 'config', 'routes', 'database', 'resources'];

/**
 * Namespace prefix => [package, 'require'|'suggest'|null]; null means allowed
 * without a declaration. The longest matching prefix wins.
 */
$packages = [
    'Illuminate' => ['laravel/framework', 'require'],
    'Carbon' => ['laravel/framework', 'require'],
    'Symfony' => ['laravel/framework', 'require'],
    'GuzzleHttp' => ['laravel/framework', 'require'],
    'Psr' => ['laravel/framework', 'require'],
    'Brick' => ['brick/math', 'require'],
    'Filament' => ['filament/filament', 'suggest'],
    'Livewire' => ['filament/filament', 'suggest'],
    'Aws' => ['aws/aws-sdk-php', 'suggest'],
    'Laravel\\Fortify' => ['laravel/fortify', 'suggest'],
    'Laravel\\Nightwatch' => ['laravel/nightwatch', 'suggest'],
    'NightOwl' => ['nightowl/agent', 'suggest'],
    'Composer' => [null, null],
    'LaravelAwsOps' => [null, null],
];

/**
 * Every fully resolved, namespaced class/function name the code refers to:
 * names in `use` statements and in code. Strings and comments are not code, and
 * single-segment names (Closure, Throwable) are global PHP, not packages.
 *
 * @return list<string>
 */
$namesIn = static function (string $code): array {
    $tokens = token_get_all($code);
    $namespace = '';
    $aliases = [];
    $names = [];
    $inUse = false;
    $inNamespace = false;

    foreach ($tokens as $token) {
        if (! is_array($token)) {
            // `;` ends a statement, `{` opens a namespace block (or a group
            // import, which stays an import), `(` follows a closure's `use`.
            if ($token === ';' || $token === '(') {
                $inUse = false;
            }
            if ($token === ';' || $token === '{') {
                $inNamespace = false;
            }

            continue;
        }

        [$id, $text] = $token;

        if ($id === T_NAMESPACE) {
            $inNamespace = true;

            continue;
        }

        // An import, a trait (resolved the same way) or a closure's `use (`.
        if ($id === T_USE) {
            $inUse = true;

            continue;
        }

        if ($id === T_NAME_FULLY_QUALIFIED) {
            $names[] = ltrim($text, '\\');

            continue;
        }

        if ($id === T_NAME_QUALIFIED) {
            if ($inNamespace) {
                $namespace = $text;
            } elseif ($inUse) {
                $names[] = $text;
                $aliases[strtolower(substr($text, strrpos($text, '\\') + 1))] = true;
            } else {
                $first = strtolower(strstr($text, '\\', true) ?: $text);
                // Relative to an import (already counted) or to the current namespace.
                if (! isset($aliases[$first])) {
                    $names[] = ltrim($namespace.'\\'.$text, '\\');
                }
            }

            continue;
        }

        if ($id === T_STRING && $inNamespace) {
            $namespace = $text;
        } elseif ($id === T_STRING && $inUse) {
            $aliases[strtolower($text)] = true;
        }
    }

    return array_values(array_filter($names, static fn (string $name): bool => str_contains($name, '\\')));
};

/**
 * @return array{0: ?string, 1: ?string}|null
 */
$packageFor = static function (string $name) use ($packages): ?array {
    $best = null;
    $bestLength = -1;

    foreach ($packages as $prefix => $package) {
        if (($name === $prefix || str_starts_with($name, $prefix.'\\')) && strlen($prefix) > $bestLength) {
            $best = $package;
            $bestLength = strlen($prefix);
        }
    }

    return $best;
};

/**
 * @return array<string, list<string>> package => files importing it
 */
$usedPackages = static function () use ($shipped, $namesIn, $packageFor): array {
    $used = [];

    foreach (PackageFiles::phpFiles($shipped) as $file) {
        foreach ($namesIn((string) file_get_contents($file)) as $name) {
            $package = $packageFor($name);
            expect($package)->not->toBeNull(substr($file, strlen(PackageFiles::root()) + 1)." uses {$name}, which no declared package provides");

            if ($package[0] !== null) {
                $used[$package[0]][] = $file;
            }
        }
    }

    return $used;
};

it('declares a package for every namespace the shipped code uses', function () use ($packages, $usedPackages): void {
    $manifest = PackageFiles::composer();
    $used = $usedPackages();

    expect($used)->toHaveKeys(['laravel/framework', 'brick/math', 'filament/filament', 'aws/aws-sdk-php']);

    foreach ($packages as [$package, $section]) {
        if ($package === null || ! isset($used[$package])) {
            continue;
        }
        expect(array_key_exists($package, $manifest[$section]))->toBeTrue("{$package} must be in {$section}");
    }
});

it('uses every package it requires', function () use ($usedPackages): void {
    $used = $usedPackages();

    foreach (array_keys(PackageFiles::composer()['require']) as $package) {
        if ($package === 'php' || str_starts_with((string) $package, 'ext-')) {
            continue;
        }
        expect(array_key_exists($package, $used))->toBeTrue("{$package} is required but never imported");
    }
});

it('needs brick/math from 0.14.2', function (): void {
    $constraint = PackageFiles::composer()['require']['brick/math'];

    expect(explode('|', $constraint)[0])->toBe('^0.14.2')
        ->and(version_compare(ltrim((string) InstalledVersions::getVersion('brick/math'), 'v'), '0.14.2', '>='))->toBeTrue()
        ->and(enum_exists(RoundingMode::class))->toBeTrue()
        ->and(defined(RoundingMode::class.'::HalfUp'))->toBeTrue();
});

it('suggests ext-intl for the console', function (): void {
    expect(PackageFiles::composer()['suggest']['ext-intl'])->toContain('console');
});

it('treats a string class name as no import', function () use ($namesIn): void {
    $code = <<<'PHP'
        <?php
        namespace LaravelAwsOps\Agent\Readers;

        use Illuminate\Support\Arr;

        final class Probe
        {
            private const Jobs = 'Laravel\Horizon\Contracts\JobRepository';
            /** @see \Laravel\Horizon\Horizon */
            public function run(): string { return Arr::first([Readers\Other::class]); }
        }
        PHP;

    expect($namesIn($code))->toBe([
        'Illuminate\Support\Arr',
        'LaravelAwsOps\Agent\Readers\Readers\Other',
    ]);
});

it('resolves group imports, aliases and fully qualified names', function () use ($namesIn): void {
    $code = <<<'PHP'
        <?php
        namespace LaravelAwsOps;

        use Illuminate\Support\{Arr, Str};
        use Brick\Math as BM;

        final class Probe
        {
            public function run(): void { new \Carbon\CarbonImmutable(); BM\BigDecimal::of(1); \Closure::class; }
        }
        PHP;

    expect($namesIn($code))->toBe([
        'Illuminate\Support',
        'Brick\Math',
        'Carbon\CarbonImmutable',
    ]);
});
