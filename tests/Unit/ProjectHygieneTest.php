<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\PackageFiles;
use Symfony\Component\Yaml\Yaml;

// Any e-mail address; the policy files publish none.
$emailPattern = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/';
$repository = 'https://github.com/henriksan/laravel-awsops';

it('points security reports to private vulnerability reporting, never to an e-mail', function () use ($emailPattern, $repository): void {
    $policy = (string) file_get_contents(PackageFiles::path('SECURITY.md'));

    expect($policy)->toContain($repository.'/security/advisories/new')
        ->and($policy)->toMatch('/^\|\s*0\.1\.x\s*\|/m')
        ->and($policy)->not->toMatch($emailPattern);
});

it('documents development, the gates and the versioning policy', function (): void {
    $guide = (string) file_get_contents(PackageFiles::path('CONTRIBUTING.md'));

    foreach ([
        'php -d memory_limit=1G vendor/bin/pest',
        'vendor/bin/phpstan analyse --memory-limit=1G',
        'vendor/bin/pint --test',
        'php .github/scripts/check-docs.php',
        'php .github/scripts/check-public-tree.php',
        '## Versioning',
        '0.x',
        'docs/upgrading.md',
        '## [Unreleased]',
        'php workbench/screenshots.php',
        '](CODE_OF_CONDUCT.md)',
        '](SECURITY.md)',
    ] as $needle) {
        expect($guide)->toContain($needle);
    }
});

it('names only the documented fake account ids', function (): void {
    $guide = (string) file_get_contents(PackageFiles::path('CONTRIBUTING.md'));

    preg_match_all('/(?<!\d)\d{12}(?!\d)/', $guide, $matches);
    $ids = array_values(array_unique($matches[0]));
    sort($ids);

    expect($ids)->toBe(['111111111111', '123456789012']);
});

it('adopts the Contributor Covenant 2.1 with a contact method', function () use ($emailPattern): void {
    $code = (string) file_get_contents(PackageFiles::path('CODE_OF_CONDUCT.md'));

    expect($code)->toContain('Contributor Covenant')
        ->and($code)->toContain('version 2.1')
        ->and($code)->toContain('Enforcement Guidelines')
        ->and($code)->toContain('https://github.com/henriksan')
        ->and($code)->not->toContain('[INSERT')
        ->and($code)->not->toMatch($emailPattern);
});

it('offers bug and feature issue forms and routes security reports privately', function (): void {
    $directory = PackageFiles::path('.github/ISSUE_TEMPLATE');

    /** @var array<string, mixed> $config */
    $config = Yaml::parseFile($directory.'/config.yml');
    $urls = array_column($config['contact_links'], 'url');

    expect($config['blank_issues_enabled'])->toBeFalse()
        ->and(array_filter($urls, fn (string $url): bool => str_ends_with($url, '/security/advisories/new')))->not->toBeEmpty();

    /** @var array<string, mixed> $bug */
    $bug = Yaml::parseFile($directory.'/bug_report.yml');
    $fields = [];
    foreach ($bug['body'] as $field) {
        if (isset($field['id'])) {
            $fields[$field['id']] = $field;
        }
    }

    foreach (['package-version', 'laravel-version', 'php-version'] as $id) {
        expect($fields)->toHaveKey($id)
            ->and($fields[$id]['type'])->toBe('input');
    }

    expect($fields['area']['type'])->toBe('dropdown')
        ->and($fields['area']['attributes']['options'])->toBe(['Agent', 'Console', 'Telemetry', 'AWS kit / Terraform', 'Other']);

    $checkboxes = array_values(array_filter($bug['body'], fn (array $field): bool => $field['type'] === 'checkboxes'));
    $redaction = collect($checkboxes)
        ->flatMap(fn (array $field): array => $field['attributes']['options'])
        ->first(fn (array $option): bool => str_contains($option['label'], 'removed secrets'));

    expect($redaction)->not->toBeNull()
        ->and($redaction['required'] ?? false)->toBeTrue();

    /** @var array<string, mixed> $feature */
    $feature = Yaml::parseFile($directory.'/feature_request.yml');
    $required = [];
    foreach ($feature['body'] as $field) {
        $required[$field['id']] = $field['validations']['required'] ?? false;
    }

    expect($required['problem'])->toBeTrue()
        ->and($required['proposal'])->toBeTrue()
        ->and($required)->toHaveKey('alternatives');
});

it('names the public repository in composer.json', function () use ($repository): void {
    $manifest = PackageFiles::composer();

    expect($manifest['homepage'])->toStartWith($repository)
        ->and(array_keys($manifest['support']))->toEqualCanonicalizing(['issues', 'source', 'docs', 'security']);

    foreach ($manifest['support'] as $url) {
        expect($url)->toStartWith($repository);
    }
});

it('exports every hygiene file', function (): void {
    $list = PackageFiles::path('release/export-paths.txt');

    if (! is_file($list)) {
        $this->markTestSkipped('release/export-paths.txt is private and absent from the public repository');
    }

    $paths = array_map('trim', (array) file($list, FILE_IGNORE_NEW_LINES));

    expect($paths)->toContain('SECURITY.md')
        ->toContain('CONTRIBUTING.md')
        ->toContain('CODE_OF_CONDUCT.md')
        ->toContain('.github/');
});
