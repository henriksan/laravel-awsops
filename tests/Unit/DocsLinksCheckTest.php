<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\CheckScripts;
use LaravelAwsOps\Tests\Support\PackageFiles;

/*
 * .github/scripts/check-docs.php: relative links, anchors by GitHub's slugs,
 * images, and nothing outside the public tree. External links are not fetched.
 */

$docs = static fn (string $root): array => CheckScripts::run('.github/scripts/check-docs.php', ['--root='.$root]);

it('passes valid file, directory, image and anchor links', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'README.md' => implode("\n", [
            '# Package',
            '',
            'See [telemetry](docs/telemetry.md "Telemetry"), [the docs](docs/), [config](config/ops.php#L2)',
            'and [its keys](docs/telemetry.md#the-keys) or [below](#usage).',
            '',
            '![Console](docs/images/console.png)',
            '',
            '## Usage',
            '',
        ]),
        'docs/telemetry.md' => "# Telemetry\n\n## The keys\n\nBack to the [README](../README.md#package).\n",
        'docs/images/console.png' => "\x89PNG\r\n\x1a\n\0",
        'config/ops.php' => "<?php\n\nreturn [];\n",
    ]));

    expect($result['output'])->toContain('0 findings')
        ->and($result['exit'])->toBe(0);
});

it('finds a broken relative link', function () use ($docs): void {
    $result = $docs(CheckScripts::tree(['README.md' => "# A\n\nRead [this](docs/missing.md).\n"]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('README.md:3: broken link docs/missing.md');
});

it('finds a missing anchor and resolves GitHub slugs', function () use ($docs): void {
    $root = CheckScripts::tree([
        'README.md' => "# A\n\n[keys](docs/t.md#opstelemetry-keys) [again](docs/t.md#opstelemetry-keys-1) [none](docs/t.md#nope)\n",
        'docs/t.md' => "# T\n\n## `ops.telemetry` keys\n\ntext\n\n## `ops.telemetry` keys\n",
    ]);
    $result = $docs($root);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('README.md:3: missing anchor #nope in docs/t.md')
        ->and($result['output'])->not->toContain('#opstelemetry-keys')
        ->and($result['output'])->toContain('1 findings');
});

it('ignores links inside fenced and inline code', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'README.md' => "# A\n\n```md\n[x](gone.md)\n```\n\n~~~\n[y](gone.md)\n~~~\n\nUse `[z](gone.md)` like this.\n",
    ]));

    expect($result['exit'])->toBe(0);
});

it('rejects absolute and scheme links', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'README.md' => "# A\n\n[a](/docs/a.md)\n[b](file:///x)\n",
        'docs/a.md' => "# a\n",
    ]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('README.md:3: use a relative link')
        ->toContain('README.md:4: use a relative link');
});

it('does not fetch external links', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'README.md' => "# A\n\n[a](https://nowhere.invalid/x) [b](http://nowhere.invalid) [c](mailto:someone@example.com)\n",
    ]));

    expect($result['exit'])->toBe(0);
});

it('checks reference-style and HTML links', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'README.md' => "# A\n\nSee [x][ref].\n\n<img src=\"docs/images/gone.png\" alt=\"\">\n\n[ref]: docs/gone.md\n",
    ]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('README.md:5: broken link docs/images/gone.png')
        ->toContain('README.md:7: broken link docs/gone.md');
});

it('finds links to files outside the public tree', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'release/export-paths.txt' => "README.md\ndocs/\n",
        'README.md' => "# A\n\n[notes](notes/private.md) [docs](docs/a.md)\n",
        'notes/private.md' => "# private\n",
        'docs/a.md' => "# a\n",
    ]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('README.md:3: links outside the public tree notes/private.md')
        ->and($result['output'])->toContain('1 findings');
});

it('rejects line anchors past the end of the file', function () use ($docs): void {
    $result = $docs(CheckScripts::tree([
        'README.md' => "# A\n\n[config](config/ops.php#L99999)\n",
        'config/ops.php' => "<?php\n\nreturn [];\n",
    ]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('README.md:3: missing anchor #L99999 in config/ops.php');
});

it('the repository passes', function () use ($docs): void {
    $result = $docs(PackageFiles::root());

    expect($result['output'])->toEndWith(" 0 findings\n")
        ->and($result['exit'])->toBe(0);
});
