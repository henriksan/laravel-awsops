<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\PackageFiles;
use LaravelAwsOps\Tools\PublicTree;

// The public documentation: an index that covers every page, a README that
// links it, and reference pages that keep up with config/ops.php and the
// commands. Pins are facts (keys, names, numbers), not prose.

$read = static fn (string $path): string => (string) file_get_contents(PackageFiles::path($path));

/**
 * Leaf keys of a nested config array, dot-joined; a list or an empty array is a leaf.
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

/** @return list<string> repo-relative public docs/*.md pages */
$docsPages = static function (): array {
    require_once PackageFiles::path('.github/scripts/PublicTree.php');

    return array_values(array_filter(
        PublicTree::files(PackageFiles::root()),
        static fn (string $path): bool => preg_match('#^docs/[^/]+\.md\z#', $path) === 1,
    ));
};

it('indexes every docs page', function () use ($read, $docsPages): void {
    $index = $read('docs/README.md');
    $pages = $docsPages();

    expect($pages)->toContain('docs/README.md')
        ->and(count($pages))->toBeGreaterThanOrEqual(10);

    foreach ($pages as $page) {
        if ($page === 'docs/README.md') {
            continue;
        }

        expect($index)->toContain('('.basename($page).')');
    }
});

it('links the index, policies, changelog and licence from the README and embeds every screenshot', function () use ($read, $docsPages): void {
    $readme = $read('README.md');

    foreach (['docs/README.md', 'CONTRIBUTING.md', 'SECURITY.md', 'CHANGELOG.md', 'LICENSE'] as $target) {
        expect($readme)->toContain("]({$target})");
    }

    $images = glob(PackageFiles::path('docs/images/*.png')) ?: [];
    expect($images)->not->toBe([]);

    $embedders = [$readme, ...array_map($read, $docsPages())];

    foreach ($images as $image) {
        $name = basename($image);
        $embedded = array_filter($embedders, static fn (string $text): bool => str_contains($text, "images/{$name})"));

        expect($embedded)->not->toBe([], "docs/images/{$name} is embedded nowhere");
    }
});

it('documents every configuration key', function () use ($read, $leafKeys): void {
    /** @var array<string, mixed> $config */
    $config = require PackageFiles::path('config/ops.php');
    unset($config['telemetry']);

    $reference = $read('docs/configuration.md');
    $keys = $leafKeys($config);

    expect($keys)->toContain('agent.scopes')
        ->and($keys)->toContain('apm.limits.response_bytes');

    foreach ($keys as $key) {
        expect($reference)->toContain("`ops.{$key}`");
    }

    expect($reference)->toContain('](telemetry.md#');
});

it('documents every per-app AWS key', function () use ($read): void {
    $reference = $read('docs/configuration.md');

    foreach ([
        'role_arn', 'cluster',
        'services.<key>.label', 'services.<key>.service', 'services.<key>.container',
        'services.<key>.log_group', 'services.<key>.stream_prefix',
        'self_service', 'node_health.log_group', 'node_health.load_balancer',
        'queues.<key>.label', 'queues.<key>.redis_connection', 'queues.<key>.redis_prefix', 'queues.<key>.queues',
        'redis_groups.<key>.label', 'redis_groups.<key>.replication_group',
        'redis_groups.<key>.redis_connection', 'redis_groups.<key>.memory_warning_percent',
        'aurora_cluster', 'alarm_prefixes', 'cost_filters.tags',
        'secrets.<key>.label', 'secrets.<key>.secret', 'secrets.<key>.restart_service', 'secrets.<key>.note',
    ] as $key) {
        expect($reference)->toContain("`{$key}`");
    }
});

it('documents every OPS_ environment variable', function () use ($read): void {
    preg_match_all("/env\\('(OPS_[A-Z0-9_]+)'/", $read('config/ops.php'), $matches);
    $names = array_values(array_unique($matches[1]));
    $reference = $read('docs/configuration.md');

    expect($names)->toContain('OPS_AGENT_ENABLED')
        ->and($names)->toContain('OPS_APM_WRITE_CONNECTION');

    foreach ($names as $name) {
        expect($reference)->toContain($name);
    }
});

it('documents every artisan command', function () use ($read, $docsPages): void {
    $commands = [];

    foreach (glob(PackageFiles::path('src/Commands/*.php')) ?: [] as $file) {
        if (preg_match('/\$signature\s*=\s*\'([a-z0-9:-]+)/', (string) file_get_contents($file), $match) === 1) {
            $commands[] = $match[1];
        }
    }

    expect($commands)->toContain('ops:pair')
        ->and(count($commands))->toBe(6);

    $docs = implode("\n", array_map($read, $docsPages()));

    foreach ($commands as $command) {
        expect($docs)->toContain($command);
    }
});

it('states the security model, the threat model and the known limits', function () use ($read): void {
    $security = $read('docs/security.md');

    foreach (['RFC 9421', 'Ed25519', '60 seconds', '5 minutes', '`OPS_AGENT_HOST`', 'Host header', 'step-up', 'audit', '## Threat model', '## Known limitations'] as $needle) {
        expect($security)->toContain($needle);
    }
});

it('explains pairing and both key rotations', function () use ($read): void {
    $pairing = $read('docs/pairing.md');

    foreach (['ops:pair', '10 minutes', 'ops:pair --list', 'ops:unpair', 'ops:keys --rotate', 'two'] as $needle) {
        expect($pairing)->toContain($needle);
    }
});

it('keeps legacy module names in the upgrade guide', function () use ($read, $docsPages): void {
    foreach ([...$docsPages(), 'README.md'] as $page) {
        if ($page === 'docs/upgrading.md') {
            continue;
        }

        $text = $read($page);

        expect(str_contains($text, 'INFRA_OPS_') || str_contains($text, 'infra-ops'))->toBeFalse("{$page} names the legacy module");
    }

    $upgrading = $read('docs/upgrading.md');

    expect($upgrading)->toContain('infra_ops_audit')
        ->and($upgrading)->toContain('`ops.tables.audit`')
        ->and($upgrading)->toContain('{path}/{app}/application');
});

it('links the AWS kit to the module reference and the example', function () use ($read): void {
    $aws = $read('docs/aws.md');

    expect($aws)->toContain('](../terraform/modules/laravel-fargate-app/README.md)')
        ->and($aws)->toContain('](../examples/fresh-app/README.md)')
        ->and($aws)->toContain('exactly one NAT gateway');
});

it('answers the common questions', function () use ($read): void {
    preg_match_all('/^### .+\?$/m', $read('docs/faq.md'), $matches);

    expect(count($matches[0]))->toBeGreaterThanOrEqual(8);
});

it('speaks of the release in the present', function () use ($read): void {
    $readme = $read('README.md');

    expect($readme)->toContain('**Status:** 0.3.0')
        ->and($readme)->not->toContain('pre-release and not yet published')
        ->and($readme)->not->toContain('will be signed');
});

it('states what an empty scope cap leaves open', function () use ($read): void {
    foreach (['docs/security.md', 'docs/configuration.md', 'docs/install-agent.md', 'config/ops.php'] as $page) {
        $text = (string) preg_replace('/\s+(\|\s+)?/', ' ', $read($page));

        expect($text)->toContain('every read and act route, health included')
            ->and($text)->toContain('unpair')
            ->and($text)->not->toContain('every route, health included, is refused')
            ->and($text)->not->toContain('still refuses every route');
    }
});

it('names the console read role\'s account-wide reads', function () use ($read): void {
    foreach (['docs/aws.md', 'terraform/modules/laravel-fargate-app/README.md'] as $page) {
        $text = (string) preg_replace('/\s+/', ' ', $read($page));

        expect($text)->toContain('account-wide')
            ->and($text)->not->toContain('read operations on this app')
            ->and($text)->not->toContain('read operations, scoped to this app');

        foreach (['GetMetricData', 'DescribeAlarms', 'GetCostAndUsage', 'GetQueryResults'] as $action) {
            expect($text)->toContain($action);
        }
    }
});
