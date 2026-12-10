<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\CheckScripts;
use LaravelAwsOps\Tests\Support\PackageFiles;

/*
 * .github/scripts/check-public-tree.php. Every offending sample below is built
 * at runtime, so this file passes the real-tree check itself.
 */

$check = static fn (string $root, array $args = []): array => CheckScripts::run('.github/scripts/check-public-tree.php', ['--root='.$root, ...$args]);

it('passes a clean tree', function () use ($check): void {
    $result = $check(CheckScripts::tree(['README.md' => "# Hello\n\nNothing to see.\n", 'src/A.php' => "<?php\n"]));

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->toContain('2 files, 0 known identifiers, 0 findings');
});

it('finds an account id that is not a documented fake', function () use ($check): void {
    $id = str_repeat('4', 12);
    $result = $check(CheckScripts::tree(['config/roles.php' => "<?php\n\$arn = 'arn:aws:iam::{$id}:role/x';\n"]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('config/roles.php:2: aws-account-id')
        ->and($result['output'])->not->toContain($id);
});

it('accepts only the two documented fakes', function () use ($check): void {
    $result = $check(CheckScripts::tree(['a.txt' => "arn:aws:iam::123456789012:role/a\narn:aws:iam::111111111111:role/b\n"]));

    expect($result['exit'])->toBe(0);
});

it('treats every other 12-digit id as real, even a familiar-looking pattern', function () use ($check): void {
    $result = $check(CheckScripts::tree(['a.txt' => 'arn:aws:sts::'.strrev('123456789012').":assumed-role/x\n"]));

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('a.txt:1: aws-account-id');
});

it('finds a base32 access key id and ignores fixture ids', function () use ($check): void {
    $real = $check(CheckScripts::tree(['a.env' => 'KEY='.'AKIA'.str_repeat('Q', 16)."\n"]));
    $fixtures = $check(CheckScripts::tree(['a.env' => "KEY=AKIAIOSFODNN7EXAMPLE\nOTHER=AKIADEFAULTCHAIN0001\n"]));

    expect($real['exit'])->toBe(1)
        ->and($real['output'])->toContain('a.env:1: aws-access-key')
        ->and($fixtures['exit'])->toBe(0);
});

it('finds a private key block but not a public key block', function () use ($check): void {
    $private = $check(CheckScripts::tree(['k.pem' => '-----BEGIN '.'RSA PRIVATE KEY-----'."\nabc\n"]));
    $public = $check(CheckScripts::tree(['k.pub' => "-----BEGIN PUBLIC KEY-----\nabc\n-----END PUBLIC KEY-----\n"]));

    expect($private['exit'])->toBe(1)
        ->and($private['output'])->toContain('k.pem:1: private-key')
        ->and($public['exit'])->toBe(0);
});

it('finds GitHub token shapes, and not a prefix split from its body by a quote and a concatenation operator', function () use ($check): void {
    $tokens = $check(CheckScripts::tree(['t.txt' => 'ghp_'.str_repeat('a', 36)."\n".'github_pat_'.str_repeat('B', 30)."\n"]));
    $split = $check(CheckScripts::tree(['T.php' => "<?php\n\$t = '".'ghp_'."'.'".str_repeat('a', 36)."';\n"]));

    expect($tokens['exit'])->toBe(1)
        ->and($tokens['output'])->toContain('t.txt:1: github-token')
        ->toContain('t.txt:2: github-token')
        ->and($split['exit'])->toBe(0);
});

it('finds e-mail addresses at real-looking domains only', function () use ($check): void {
    $real = $check(CheckScripts::tree(['a.md' => 'Write to ops@'.'corp-mail.io'."\n"]));
    $reserved = $check(CheckScripts::tree([
        'a.md' => "ops@example.test hello@example.com x@db.internal a@b.c\n",
        'composer.lock' => '{"email": "dev@'.'corp-mail.io"}'."\n",
    ]));

    expect($real['exit'])->toBe(1)
        ->and($real['output'])->toContain('a.md:1: email')
        ->and($real['output'])->not->toContain('corp-mail')
        ->and($reserved['exit'])->toBe(0);
});

it('finds a home-directory path but not a bare /home/ string', function () use ($check): void {
    $path = $check(CheckScripts::tree(['a.sh' => 'cd /'.'home/alice/project'."\n"]));
    $bare = $check(CheckScripts::tree(['a.sh' => "ls /home/ && echo done\n"]));

    expect($path['exit'])->toBe(1)
        ->and($path['output'])->toContain('a.sh:1: home-path')
        ->and($bare['exit'])->toBe(0);
});

it('finds foreign or closed-source licence notices', function () use ($check): void {
    $foreign = $check(CheckScripts::tree([
        'a.php' => "<?php\n// Copyright Someone. All rights ".'reserved.'."\n",
        'b.js' => '// SPDX-License-Identifier'.": GPL-3.0-only\n",
    ]));
    $mit = $check(CheckScripts::tree([
        'a.js' => "// SPDX-License-Identifier: MIT\n",
        'app.css' => "/*! tailwindcss v4.1.0 | MIT License | https://tailwindcss.com */\n",
    ]));

    expect($foreign['exit'])->toBe(1)
        ->and($foreign['output'])->toContain('a.php:2: foreign-licence')
        ->toContain('b.js:1: foreign-licence')
        ->and($mit['exit'])->toBe(0);
});

it('finds a listed identifier case-insensitively without echoing it', function () use ($check): void {
    $list = CheckScripts::tree(['list.txt' => "zeta-?corp\n"]).'/list.txt';
    $result = $check(CheckScripts::tree(['notes.md' => "Built for Zeta-Corp.\n"]), ['--identifiers='.$list]);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('notes.md:1: internal identifier (list entry 1)')
        ->and($result['output'])->toContain('1 known identifiers')
        ->and($result['output'])->not->toContain('Zeta');
});

it('scans only allow-listed paths in the development repository', function () use ($check): void {
    $root = CheckScripts::tree([
        'release/export-paths.txt' => "# public\nsrc/\n",
        'release/internal-identifiers.txt' => "zeta-?corp\n",
        'private/notes.md' => "zeta corp\n",
        'src/A.php' => "<?php // zetacorp\n",
    ]);
    $result = $check($root);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('src/A.php:1: internal identifier (list entry 1)')
        ->and($result['output'])->not->toContain('private/')
        ->and($result['output'])->toContain('1 files, 1 known identifiers, 1 findings');
});

it('skips binary files', function () use ($check): void {
    $list = CheckScripts::tree(['list.txt' => "zeta-?corp\n"]).'/list.txt';
    $root = CheckScripts::tree([
        'logo.png' => "\x89PNG\r\n\x1a\n\0zeta-corp\n",
        'blob.bin' => "\x89PNG\r\n\x1a\n\0zeta-corp\n",
    ]);

    expect($check($root, ['--identifiers='.$list])['exit'])->toBe(0);
});

it('rejects an invalid identifier regex with exit 2 naming the line', function () use ($check): void {
    $list = CheckScripts::tree(['list.txt' => "# comment\nzeta\n(unclosed\n"]).'/list.txt';
    $result = $check(CheckScripts::tree(['a.txt' => "x\n"]), ['--identifiers='.$list]);

    expect($result['exit'])->toBe(2)
        ->and($result['output'])->toContain('identifiers line 3:');
});

it('rejects a missing root with exit 2', function () use ($check): void {
    expect($check(CheckScripts::freshPath())['exit'])->toBe(2)
        ->and(CheckScripts::run('.github/scripts/check-public-tree.php', ['--bogus'])['exit'])->toBe(2);
});

it('the repository passes', function () use ($check): void {
    $result = $check(PackageFiles::root());

    expect($result['output'])->toEndWith(" 0 findings\n")
        ->and($result['exit'])->toBe(0);

    if (is_file(PackageFiles::path('release/export-paths.txt'))) {
        preg_match('/(\d+) known identifiers/', $result['output'], $known);
        expect((int) ($known[1] ?? 0))->toBeGreaterThanOrEqual(15);
    }
});

it('runs the checks in CI without Composer', function (): void {
    $workflow = PackageFiles::ciWorkflow();
    $job = $workflow['jobs']['public-tree'] ?? null;

    expect($job)->toBeArray();

    $runs = array_values(array_filter(array_map(static fn (array $step): ?string => $step['run'] ?? null, $job['steps'])));

    expect($runs)->toContain('php .github/scripts/check-docs.php')
        ->toContain('php .github/scripts/check-public-tree.php');

    foreach ($runs as $run) {
        expect($run)->not->toContain('composer');
    }

    expect($job)->not->toHaveKey('permissions')
        ->and($workflow['permissions'])->toBe(['contents' => 'read']);
});
