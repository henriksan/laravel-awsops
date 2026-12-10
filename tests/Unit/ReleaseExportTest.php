<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\CheckScripts;
use LaravelAwsOps\Tests\Support\PackageFiles;
use LaravelAwsOps\Tools\PublicTree;

/*
 * release/export.php — private, so these tests only run in the development
 * repository; the public repository has no release/ directory.
 */

beforeEach(function (): void {
    if (! is_file(PackageFiles::path('release/export.php'))) {
        $this->markTestSkipped('release/export.php is private and absent from the public repository');
    }

    require_once PackageFiles::path('.github/scripts/PublicTree.php');
});

$exported = static function (): string {
    static $destination = null;

    if ($destination === null) {
        $destination = CheckScripts::freshPath();
        $result = CheckScripts::run('release/export.php', [$destination, '--allow-dirty']);

        expect($result['output'])->toContain('ready for review — do not publish before reading it')
            ->and($result['exit'])->toBe(0);
    }

    return $destination;
};

/** @return array<string, string> mode per tracked path */
$modes = static function (): array {
    $modes = [];

    foreach (explode("\0", (string) PublicTree::git(PackageFiles::root(), ['ls-files', '-s', '-z'])) as $entry) {
        if (preg_match('~^(\d{6}) [0-9a-f]+ \d\t(.+)$~s', $entry, $match) === 1) {
            $modes[$match[2]] = $match[1];
        }
    }

    return $modes;
};

it('exports the public tree and only it', function () use ($exported, $modes): void {
    $destination = $exported();

    foreach (['src/OpsServiceProvider.php', 'examples/fresh-app/composer.json', 'docs/telemetry.md', '.github/workflows/ci.yml', '.github/scripts/check-docs.php', 'LICENSE'] as $file) {
        expect(is_file($destination.'/'.$file))->toBeTrue("{$file} is exported");
    }

    $public = array_flip(PublicTree::files(PackageFiles::root()));
    $private = array_filter(array_keys($modes()), static fn (string $path): bool => ! isset($public[$path]));

    expect($private)->not->toBeEmpty();

    foreach ($private as $path) {
        expect(file_exists($destination.'/'.$path))->toBeFalse("{$path} is private");
    }

    expect(file_exists($destination.'/release'))->toBeFalse();
});

it('keeps executable bits', function () use ($exported, $modes): void {
    $destination = $exported();
    $public = array_flip(PublicTree::files(PackageFiles::root()));
    $executables = array_keys(array_filter($modes(), static fn (string $mode, string $path): bool => $mode === '100755' && isset($public[$path]), ARRAY_FILTER_USE_BOTH));

    expect($executables)->toContain('stubs/aws/docker/entrypoint.sh');

    foreach ($executables as $path) {
        expect(is_executable($destination.'/'.$path))->toBeTrue("{$path} keeps its executable bit");
    }

    expect(is_executable($destination.'/composer.json'))->toBeFalse();
});

it('refuses a non-empty destination and a destination inside the repository', function (): void {
    $occupied = CheckScripts::tree(['keep.txt' => "x\n"]);
    $inside = PackageFiles::path('build/export-test-'.bin2hex(random_bytes(4)));

    $first = CheckScripts::run('release/export.php', [$occupied, '--allow-dirty']);
    $second = CheckScripts::run('release/export.php', [$inside, '--allow-dirty']);

    expect($first['exit'])->not->toBe(0)
        ->and(array_values(array_diff(scandir($occupied) ?: [], ['.', '..'])))->toBe(['keep.txt'])
        ->and($second['exit'])->not->toBe(0)
        ->and($second['output'])->toContain('inside the repository')
        ->and(file_exists($inside))->toBeFalse();
});

it('lists only existing paths', function (): void {
    $files = PublicTree::files(PackageFiles::root());

    foreach (PublicTree::allowList(PackageFiles::root()) ?? [] as $entry) {
        $matches = array_filter($files, static fn (string $file): bool => str_ends_with($entry, '/') ? str_starts_with($file, $entry) : $file === $entry);

        expect($matches)->not->toBeEmpty("{$entry} matches no file");
    }
});
