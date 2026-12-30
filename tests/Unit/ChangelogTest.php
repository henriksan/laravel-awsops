<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\PackageFiles;

// CHANGELOG.md records the first release, 0.1.0, under an empty Unreleased
// section, links both to the public repository and keeps the qualified
// telemetry wording.

$changelog = static fn (): string => (string) file_get_contents(PackageFiles::path('CHANGELOG.md'));

/** The body of one '## ' section, up to the next '## ' heading or the link references. */
$section = static function (string $text, string $heading): string {
    $start = strpos($text, $heading."\n");
    expect($start)->not->toBeFalse();

    $body = substr($text, $start + strlen($heading) + 1);
    $next = preg_match('/^(## |\[[^\]]+\]: )/m', $body, $match, PREG_OFFSET_CAPTURE) === 1
        ? $match[0][1]
        : strlen($body);

    return substr($body, 0, $next);
};

it('releases the latest version under an empty Unreleased section', function () use ($changelog) {
    $text = $changelog();

    preg_match_all('/^## .*$/m', $text, $headings, PREG_OFFSET_CAPTURE);
    expect(count($headings[0]))->toBeGreaterThanOrEqual(2);

    [$first, $second] = [$headings[0][0], $headings[0][1]];
    expect($first[0])->toBe('## [Unreleased]');
    expect($second[0])->toMatch('/^## \[0\.\d+\.\d+\] - \d{4}-\d{2}-\d{2}$/');

    $date = substr($second[0], (int) strpos($second[0], '] - ') + 4);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    expect($parsed instanceof DateTimeImmutable ? $parsed->format('Y-m-d') : null)->toBe($date);

    $between = substr($text, $first[1] + strlen($first[0]), $second[1] - $first[1] - strlen($first[0]));
    expect($between)->not->toMatch('/^### /m');
});

it('records a first release, not changes to one', function () use ($changelog, $section) {
    $text = $changelog();
    expect(preg_match('/^## \[0\.1\.0\] - .*$/m', $text, $heading))->toBe(1);

    $release = $section($text, $heading[0] ?? '');

    expect($release)->toMatch('/^### Added$/m')
        ->and($release)->toMatch('/^### Security$/m')
        ->and($release)->not->toMatch('/^### Changed$/m')
        ->and($release)->not->toMatch('/^### Removed$/m');
});

it('links every version to the public repository', function () use ($changelog) {
    $text = $changelog();

    expect($text)->toMatch('#^\[Unreleased\]: https://github\.com/henriksan/laravel-awsops/compare/v0\.3\.2\.\.\.HEAD$#m')
        ->and($text)->toMatch('#^\[0\.3\.2\]: https://github\.com/henriksan/laravel-awsops/compare/v0\.3\.1\.\.\.v0\.3\.2$#m')
        ->and($text)->toMatch('#^\[0\.3\.1\]: https://github\.com/henriksan/laravel-awsops/compare/v0\.3\.0\.\.\.v0\.3\.1$#m')
        ->and($text)->toMatch('#^\[0\.3\.0\]: https://github\.com/henriksan/laravel-awsops/compare/v0\.2\.0\.\.\.v0\.3\.0$#m')
        ->and($text)->toMatch('#^\[0\.2\.0\]: https://github\.com/henriksan/laravel-awsops/compare/v0\.1\.0\.\.\.v0\.2\.0$#m')
        ->and($text)->toMatch('#^\[0\.1\.0\]: https://github\.com/henriksan/laravel-awsops/releases/tag/v0\.1\.0$#m');
});

it('states the delivery guarantee without overclaiming', function () use ($changelog) {
    expect($changelog())->not->toContain('never writes a batch twice');
});

it('points to the versioning policy', function () use ($changelog) {
    expect($changelog())->toContain('CONTRIBUTING.md#versioning');
});

it('versions by tag only', function () {
    $composer = json_decode((string) file_get_contents(PackageFiles::path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($composer)->not->toHaveKey('version');
});
