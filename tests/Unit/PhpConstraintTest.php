<?php

declare(strict_types=1);

use LaravelAwsOps\Support\PhpConstraint;
use LaravelAwsOps\Tests\Support\AwsKitFiles;
use LaravelAwsOps\Tests\Support\PackageFiles;

$assertParity = static function (string $constraint): void {
    $parsed = PhpConstraint::parse($constraint);

    foreach (range(2, 7) as $minor) {
        expect($parsed->allowsMinor(8, $minor))->toBe(
            AwsKitFiles::semverAllows($constraint, "8.{$minor}"),
            "'{$constraint}' on 8.{$minor}",
        );
    }
};

it('agrees with Composer on every PHP requirement in this package\'s lock', function () use ($assertParity): void {
    $lock = PackageFiles::composerLock();
    $constraints = [];

    foreach ([...$lock['packages'], ...$lock['packages-dev']] as $package) {
        $php = $package['require']['php'] ?? null;

        if (is_string($php)) {
            $constraints[$php] = true;
        }
    }

    expect(count($constraints))->toBeGreaterThan(10);

    foreach (array_keys($constraints) as $constraint) {
        $assertParity((string) $constraint);
    }
});

it('agrees with Composer on hand-written constraints', function (string $constraint) use ($assertParity): void {
    $assertParity($constraint);
})->with([
    '^8.3', '~8.4', '~8.4.0', '>=8.4 <8.5', '<8.5 >=8.4', '>= 8.4 , < 8.5', '^8.3 || ^8.4', '^8.2|^8.3',
    '8.4.*', '8.x', '*', '8.4', '8.4.3', '!=8.4.3', '<>8.4.3', '>8.4', '<=8.5.0', '<8.4.5', '>=8.4.5',
    '8.1 - 8.6', '8.3 - 8.4.2', '8.3.0 - 8.5.1', 'v8.4.0', '^8.4.1', '>=7.2.5 <9',
]);

it('gives the same answer whatever the order', function (string $left, string $right): void {
    $a = PhpConstraint::parse($left);
    $b = PhpConstraint::parse($right);

    foreach (range(2, 7) as $minor) {
        expect($a->allowsMinor(8, $minor))->toBe($b->allowsMinor(8, $minor), "'{$left}' vs '{$right}' on 8.{$minor}");
    }
})->with([
    ['>=8.4 <8.5', '<8.5 >=8.4'],
    ['>=8.4,<8.5', '<8.5,>=8.4'],
    ['^8.3|^8.4', '^8.4|^8.3'],
    ['^8.3 || ^8.4', '^8.4||^8.3'],
    ['>= 8.4 < 8.5', '<8.5 >= 8.4'],
]);

it('allows 8.4 and not 8.5 for <8.5 >=8.4', function (): void {
    $parsed = PhpConstraint::parse('<8.5 >=8.4');

    expect($parsed->allowsMinor(8, 4))->toBeTrue()
        ->and($parsed->allowsMinor(8, 5))->toBeFalse()
        ->and($parsed->allowsMinor(8, 3))->toBeFalse();
});

it('reads exact versions and in-minor upper bounds as excluding the image\'s patch', function (): void {
    foreach (['8.4.3', '<8.4.5', '<=8.4.10'] as $constraint) {
        expect(PhpConstraint::parse($constraint)->allowsMinor(8, 4))->toBeFalse($constraint);
    }

    foreach (['>=8.4.5', '!=8.4.3', '~8.4.0'] as $constraint) {
        expect(PhpConstraint::parse($constraint)->allowsMinor(8, 4))->toBeTrue($constraint);
    }

    expect(PhpConstraint::parse('<=8.5.0')->allowsMinor(8, 4))->toBeTrue()
        ->and(PhpConstraint::parse('<=8.5.0')->allowsMinor(8, 5))->toBeFalse();
});

it('rejects what it cannot read', function (string $constraint): void {
    try {
        PhpConstraint::parse($constraint);
    } catch (InvalidArgumentException $e) {
        expect(preg_match("/'([^']*)'/", $e->getMessage(), $match))->toBe(1, $e->getMessage())
            ->and(str_contains($constraint, $match[1]))->toBeTrue("'{$match[1]}' is not part of '{$constraint}'");

        return;
    }

    $this->fail("'{$constraint}' was read");
})->with([
    'empty' => [''],
    'blank' => ['   '],
    '^8.3@dev', '8.4.x-dev', 'dev-main', '>=8.4.*', '^0.3', '8.*.1', '^8.3 ||', '|| ^8.3', '>=8.4,',
    '8.4.0.1', 'abc', '8.4 as 8.3', '>=',
]);
