<?php

declare(strict_types=1);

use LaravelAwsOps\Support\AwsKit;
use LaravelAwsOps\Support\PhpConstraint;
use LaravelAwsOps\Tests\Support\AwsKitFiles;
use LaravelAwsOps\Tests\Support\PackageFiles;

/** A composer.lock with [name, require.php] packages and dev packages. */
$awsKitLock = static function (array $packages, array $dev = []): array {
    $entries = static fn (array $list): array => array_map(
        static fn (array $p): array => ['name' => $p[0], 'require' => ['php' => $p[1]]],
        $list,
    );

    return ['packages' => $entries($packages), 'packages-dev' => $entries($dev)];
};

it('chooses the lowest PHP the kit builds that every requirement allows', function (?array $composer, ?array $lock, string $running, string $version, string $source): void {
    $result = AwsKit::phpVersion($composer, $lock, $running);

    expect($result['version'])->toBe($version)
        ->and($result['source'])->toStartWith($source)
        ->and(AwsKit::SupportedPhp)->toContain($result['version'])
        ->and(version_compare($result['version'], AwsKit::MinimumPhp, '>='))->toBeTrue();

    $requirements = [(string) PackageFiles::composer()['require']['php']];

    if (is_string($composer['require']['php'] ?? null)) {
        $requirements[] = $composer['require']['php'];
    }

    foreach ($lock['packages'] ?? [] as $package) {
        $requirements[] = $package['require']['php'];
    }

    foreach ($requirements as $requirement) {
        expect(AwsKitFiles::semverAllows($requirement, $result['version']))->toBeTrue("{$result['version']} against '{$requirement}'");
    }

    $byRequirements = ! isset($composer['config']['platform']['php']) && ! str_starts_with($result['source'], 'the running PHP');

    if ($byRequirements) {
        foreach (AwsKit::SupportedPhp as $lower) {
            if (version_compare($lower, $result['version'], '>=')) {
                break;
            }

            $excluded = false;
            foreach ($requirements as $requirement) {
                $excluded = $excluded || ! AwsKitFiles::semverAllows($requirement, $lower);
            }

            expect($excluded)->toBeTrue("{$lower} would meet every requirement, below {$result['version']}");
        }
    }
})->with([
    '^8.3' => [['require' => ['php' => '^8.3']], null, '8.5.13', '8.3', 'composer.json require.php ^8.3'],
    '^8.4|^8.3' => [['require' => ['php' => '^8.4|^8.3']], null, '8.5.13', '8.3', 'composer.json require.php'],
    '^8.3|^8.4' => [['require' => ['php' => '^8.3|^8.4']], null, '8.5.13', '8.3', 'composer.json require.php'],
    '>=8.4 <8.5' => [['require' => ['php' => '>=8.4 <8.5']], null, '8.5.13', '8.4', 'composer.json require.php'],
    '<8.5 >=8.4' => [['require' => ['php' => '<8.5 >=8.4']], null, '8.5.13', '8.4', 'composer.json require.php'],
    '<8.5,>=8.4' => [['require' => ['php' => '<8.5,>=8.4']], null, '8.5.13', '8.4', 'composer.json require.php'],
    '>=8.2 <8.5' => [['require' => ['php' => '>=8.2 <8.5']], null, '8.5.13', '8.3', 'composer.json require.php'],
    '~8.4.0' => [['require' => ['php' => '~8.4.0']], null, '8.5.13', '8.4', 'composer.json require.php'],
    '8.4.*' => [['require' => ['php' => '8.4.*']], null, '8.5.13', '8.4', 'composer.json require.php'],
    '^8' => [['require' => ['php' => '^8']], null, '8.5.13', '8.3', 'composer.json require.php'],
    '>=8.4.5' => [['require' => ['php' => '>=8.4.5']], null, '8.5.13', '8.4', 'composer.json require.php'],
    '8.3 - 8.6' => [['require' => ['php' => '8.3 - 8.6']], null, '8.5.13', '8.3', 'composer.json require.php'],
    'lock needs 8.4' => [['require' => ['php' => '^8.3']], $awsKitLock([['symfony/console', '>=8.4.1']]), '8.5.13', '8.4', 'composer.json require.php ^8.3 and composer.lock'],
    'lock with hyphen range' => [['require' => ['php' => '^8.3']], $awsKitLock([['nette/schema', '8.1 - 8.6'], ['acme/b', '^8.2']]), '8.5.13', '8.3', 'composer.json require.php ^8.3 and composer.lock'],
    'dev packages ignored' => [['require' => ['php' => '^8.3']], $awsKitLock([], [['acme/dev', '>=8.5']]), '8.5.13', '8.3', 'composer.json require.php ^8.3'],
    'lock only' => [['require' => []], $awsKitLock([['acme/a', '>=8.4']]), '8.5.13', '8.4', 'composer.lock'],
    'platform 8.5.0' => [['require' => ['php' => '^8.3'], 'config' => ['platform' => ['php' => '8.5.0']]], null, '8.4.2', '8.5', 'composer.json config.platform.php 8.5.0'],
    'platform 8.4' => [['require' => ['php' => '^8.3'], 'config' => ['platform' => ['php' => '8.4']]], $awsKitLock([['acme/a', '>=8.4.1']]), '8.5.13', '8.4', 'composer.json config.platform.php 8.4'],
    'no composer files' => [null, null, '8.5.13', '8.5', 'the running PHP 8.5.13'],
    'empty composer.json' => [[], null, '8.4.2', '8.4', 'the running PHP 8.4.2'],
]);

it('gives the same choice whatever the order', function (string $left, string $right): void {
    $a = AwsKit::phpVersion(['require' => ['php' => $left]], null, '8.5.13');
    $b = AwsKit::phpVersion(['require' => ['php' => $right]], null, '8.5.13');

    expect($a['version'])->toBe($b['version']);
})->with([
    ['>=8.4 <8.5', '<8.5 >=8.4'],
    ['>=8.4,<8.5', '<8.5,>=8.4'],
    ['^8.3|^8.4', '^8.4|^8.3'],
    ['^8.3 || ^8.4', '^8.4||^8.3'],
    ['>= 8.4 < 8.5', '<8.5 >= 8.4'],
]);

it('picks 8.4 for both orders of >=8.4 <8.5', function (): void {
    expect(AwsKit::phpVersion(['require' => ['php' => '<8.5 >=8.4']], null, '8.5.13')['version'])->toBe('8.4')
        ->and(AwsKit::phpVersion(['require' => ['php' => '>=8.4 <8.5']], null, '8.5.13')['version'])->toBe('8.4');
});

it('refuses requirements it cannot read or the kit cannot build', function (?array $composer, ?array $lock, string $running, array $fragments): void {
    try {
        AwsKit::phpVersion($composer, $lock, $running);
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('Pass --php=');

        foreach ($fragments as $fragment) {
            expect($e->getMessage())->toContain($fragment);
        }

        return;
    }

    $this->fail('No refusal');
})->with([
    'stability flag' => [['require' => ['php' => '^8.3@dev']], null, '8.5.13', ['^8.3@dev']],
    'dev version' => [['require' => ['php' => '8.4.x-dev']], null, '8.5.13', ['8.4.x-dev']],
    'dev branch' => [['require' => ['php' => 'dev-main']], null, '8.5.13', ['dev-main']],
    'exact patch' => [['require' => ['php' => '8.4.3']], null, '8.5.13', ['No PHP the kit builds', "'8.4.3'"]],
    '^7.4' => [['require' => ['php' => '^7.4']], null, '8.5.13', ['No PHP the kit builds']],
    '>=8.6' => [['require' => ['php' => '>=8.6']], null, '8.5.13', ['No PHP the kit builds']],
    '<8.3' => [['require' => ['php' => '<8.3']], null, '8.5.13', ['No PHP the kit builds']],
    'lock conflict' => [['require' => ['php' => '^8.3']], $awsKitLock([['acme/old', '<8.4'], ['acme/new', '>=8.5']]), '8.5.13', ['acme/old', 'acme/new']],
    'unreadable lock' => [['require' => ['php' => '^8.3']], $awsKitLock([['acme/odd', '>=8.1-dev']]), '8.5.13', ['composer.lock acme/odd']],
    'platform 8.2.0' => [['config' => ['platform' => ['php' => '8.2.0']]], null, '8.5.13', ['8.3, 8.4 and 8.5']],
    'platform 8.6.0' => [['config' => ['platform' => ['php' => '8.6.0']]], null, '8.5.13', ['8.3, 8.4 and 8.5']],
    'platform latest' => [['config' => ['platform' => ['php' => 'latest']]], null, '8.5.13', ['is not a PHP version']],
    'platform against require' => [['require' => ['php' => '~8.4.0'], 'config' => ['platform' => ['php' => '8.5.0']]], null, '8.5.13', ['does not meet']],
    'unsupported running PHP' => [null, null, '8.6.1', ['8.6.1']],
]);

it('builds the PHP versions the package is tested and allowed on', function (): void {
    $own = (string) PackageFiles::composer()['require']['php'];

    expect(AwsKit::SupportedPhp)->toBe(PackageFiles::ciWorkflow()['jobs']['tests']['strategy']['matrix']['php'])
        ->and(AwsKit::MinimumPhp)->toBe(AwsKit::SupportedPhp[0]);

    foreach (AwsKit::SupportedPhp as $minor) {
        [$major, $number] = array_map('intval', explode('.', $minor));

        expect(PhpConstraint::parse($own)->allowsMinor($major, $number))->toBeTrue($minor)
            ->and(AwsKitFiles::semverAllows($own, $minor))->toBeTrue($minor);
    }
});

it('validates --php values', function (): void {
    foreach (['8.3', '8.4', '8.5', '8.6'] as $valid) {
        expect(AwsKit::validPhp($valid))->toBeTrue($valid);
    }

    foreach (['8', '8.2', 'eight', '8.4.1'] as $invalid) {
        expect(AwsKit::validPhp($invalid))->toBeFalse($invalid);
    }
});

it('validates names', function (string $name, bool $valid): void {
    expect(AwsKit::validName($name))->toBe($valid);
})->with([
    ['shop', true], ['my-shop-1', true], ['ab', true],
    ['Shop', false], ['-shop', false], ['shop-', false], ['sh--op', false], [str_repeat('a', 21), false], ['a', false],
]);

it('validates regions', function (string $region, bool $valid): void {
    expect(AwsKit::validRegion($region))->toBe($valid);
})->with([
    ['eu-west-1', true], ['us-gov-west-1', true], ['ap-southeast-2', true],
    ['eu_west_1', false], ['EU-WEST-1', false], ['eu-west', false],
]);

it('renders every token and refuses a leftover one', function (): void {
    expect(AwsKit::render('__AWSOPS_APP_NAME__/__AWSOPS_REGION__/__AWSOPS_PHP_VERSION__', 'a1', 'eu-west-1', '8.4'))->toBe('a1/eu-west-1/8.4');

    expect(fn () => AwsKit::render('__AWSOPS_OTHER__', 'a1', 'eu-west-1', '8.4'))->toThrow(RuntimeException::class);
});

it('lists only existing, distinct, relative sources and targets', function (): void {
    $files = AwsKit::files();

    foreach ($files as $target => $file) {
        $source = PackageFiles::path($file['source']);

        expect(is_file($source))->toBeTrue($file['source'])
            ->and(filesize($source))->toBeGreaterThan(0)
            ->and(AwsKit::packagePath($file['source']))->toBe($source)
            ->and(str_starts_with($target, '/'))->toBeFalse($target)
            ->and(in_array('..', explode('/', $target), true))->toBeFalse($target);
    }

    expect(array_unique(array_keys($files)))->toHaveCount(count($files));

    $executables = array_keys(array_filter($files, static fn (array $file): bool => $file['executable']));
    $scripts = array_values(array_filter(array_keys($files), static fn (string $target): bool => preg_match('#^docker/[^/]+\.sh$#', $target) === 1));

    expect($executables)->toBe($scripts)->and($scripts)->not->toBeEmpty();
});

it('publishes every stub and uses only known tokens', function (): void {
    $sources = array_column(AwsKit::files(), 'source');

    foreach (AwsKitFiles::allStubFiles() as $stub) {
        expect($sources)->toContain($stub);

        preg_match_all('/__AWSOPS_[A-Z_]+__/', (string) file_get_contents(PackageFiles::path($stub)), $matches);

        foreach ($matches[0] as $token) {
            expect([AwsKit::NameToken, AwsKit::RegionToken, AwsKit::PhpToken])->toContain($token);
        }
    }
});
