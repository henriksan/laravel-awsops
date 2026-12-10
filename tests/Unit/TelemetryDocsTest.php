<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\PackageFiles;

/**
 * Leaf keys of a nested config array, dot-joined (sampling.requests, maintenance.prune_at).
 *
 * @param  array<string, mixed>  $config
 * @return list<string>
 */
$leafKeys = static function (array $config, string $prefix = '') use (&$leafKeys): array {
    $keys = [];

    foreach ($config as $key => $value) {
        $path = $prefix.$key;

        if (is_array($value) && $value !== [] && ! array_is_list($value)) {
            array_push($keys, ...$leafKeys($value, $path.'.'));
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
};

it('is a public guide linked from the README, not an adoption spec', function (): void {
    expect(is_file(PackageFiles::path('docs/telemetry.md')))->toBeTrue();

    $adoption = glob(PackageFiles::path('docs/adoption/*')) ?: [];
    $telemetryInAdoption = array_filter($adoption, static fn (string $file): bool => str_contains(strtolower(basename($file)), 'telemetry'));

    expect($telemetryInAdoption)->toBe([]);

    $readme = (string) file_get_contents(PackageFiles::path('README.md'));

    expect($readme)->toContain('(docs/telemetry.md)')
        ->and($readme)->toContain('TelemetryWriter')
        ->and($readme)->toContain('`laravel/nightwatch ^1.26` and `nightowl/agent 2.4.8`')
        ->and($readme)->not->toContain('docs/adoption/')
        ->and($readme)->not->toContain('docs/PLAN.md');
});

it('documents every ops.telemetry key', function () use ($leafKeys): void {
    /** @var array<string, mixed> $config */
    $config = require PackageFiles::path('config/ops.php');
    $guide = (string) file_get_contents(PackageFiles::path('docs/telemetry.md'));

    $keys = $leafKeys($config['telemetry']);

    expect($keys)->toContain('sampling.requests')
        ->and($keys)->toContain('maintenance.prune_at')
        ->and(count($keys))->toBe(15);

    foreach ($keys as $key) {
        expect($guide)->toContain("`{$key}`");
    }
});

it('gives the worker guidance', function (): void {
    $guide = (string) file_get_contents(PackageFiles::path('docs/telemetry.md'));

    expect($guide)->toContain('--queue=default,ops-telemetry')
        ->and($guide)->not->toMatch('/--queue=ops-telemetry,/')
        ->and($guide)->toMatch("/'ops-telemetry' => \\[[^\\]]*'queue' => \\['ops-telemetry'\\],[^\\]]*'maxProcesses' => 1,/s")
        ->and($guide)->toContain('NIGHTOWL_ENABLED=false')
        ->and($guide)->toContain('OPS_TELEMETRY_ENABLED=true')
        ->and($guide)->toContain('nightowl/agent:2.4.8')
        ->and($guide)->toContain('"no-api": true')
        ->and($guide)->toContain('php artisan nightowl:migrate')
        ->and($guide)->toContain('ops:telemetry:status');
});

it('uses no legacy module names', function (string $file): void {
    $contents = (string) file_get_contents(PackageFiles::path($file));

    expect(preg_match('/INFRA_OPS_|infra-ops::/', $contents))->toBe(0);
})->with(['docs/telemetry.md', 'README.md']);

it('states the delivery guarantee and its windows', function (): void {
    $guide = (string) file_get_contents(PackageFiles::path('docs/telemetry.md'));

    expect($guide)->toContain('at most once')
        ->and($guide)->toContain('ambiguous')
        ->and($guide)->toContain('### The commit fence')
        ->and($guide)->toContain('A claim evicted from the store')
        ->and($guide)->toContain('A worker that dies mid-write')
        ->and($guide)->toContain('whose outcome is unknown');
});

it('gives Redis timeout guidance', function (): void {
    $guide = (string) file_get_contents(PackageFiles::path('docs/telemetry.md'));

    expect($guide)->toContain('### Redis timeouts')
        ->and($guide)->toContain('read_timeout');
});

it('names the windows that can write a batch twice', function (): void {
    $guide = (string) file_get_contents(PackageFiles::path('docs/telemetry.md'));
    $start = strpos($guide, '## Delivery guarantees');
    $end = strpos($guide, '## No feedback loop');

    expect($start)->not->toBeFalse()
        ->and($end)->not->toBeFalse();

    $delivery = substr($guide, (int) $start, (int) $end - (int) $start);

    expect($delivery)->toContain('57')
        ->and($delivery)->toContain('58')
        ->and($delivery)->toContain('XX')
        ->and($delivery)->toContain('reconnect');

    $readme = (string) file_get_contents(PackageFiles::path('README.md'));

    expect($readme)->not->toContain('never writes a batch twice');
});
