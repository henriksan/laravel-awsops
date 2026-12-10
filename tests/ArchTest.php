<?php

declare(strict_types=1);

use LaravelAwsOps\Tests\Support\PackageFiles;

arch('LaravelAwsOps does not use App')
    ->expect('LaravelAwsOps')
    ->not->toUse('App');

arch('LaravelAwsOps uses strict types')
    ->expect('LaravelAwsOps')
    ->toUseStrictTypes();

it('ships no App\\ string', function (): void {
    $offending = PackageFiles::matching(
        PackageFiles::phpFiles(['src', 'config', 'database', 'resources', 'routes']),
        '/(?<![\w\\\\])\\\\?App\\\\/',
    );

    expect($offending)->toBe([], 'App\\ referenced in: '.implode(', ', $offending));
});

arch('only the Filament and Http layers use Filament or Livewire')
    ->expect([
        'LaravelAwsOps\Aws',
        'LaravelAwsOps\Audit',
        'LaravelAwsOps\Security',
        'LaravelAwsOps\Secrets',
        'LaravelAwsOps\Artisan',
        'LaravelAwsOps\GitHub',
        'LaravelAwsOps\Apm',
        'LaravelAwsOps\Actions',
        'LaravelAwsOps\Models',
        'LaravelAwsOps\Console',
        'LaravelAwsOps\Contracts',
        'LaravelAwsOps\Operators',
        'LaravelAwsOps\Settings',
        'LaravelAwsOps\Support',
        'LaravelAwsOps\Agent',
        'LaravelAwsOps\Signing',
        'LaravelAwsOps\Remote',
        'LaravelAwsOps\Commands',
        'LaravelAwsOps\Fleet',
        'LaravelAwsOps\Connections',
        'LaravelAwsOps\Telemetry',
    ])
    ->not->toUse(['Filament', 'Livewire']);

/*
 * Telemetry runs in every host process that records (requests, jobs,
 * commands) and on queue workers: it never reaches the console UI, the
 * AWS read/write layers, the APM pages or the agent.
 */
arch('telemetry stays off the console, AWS, APM and agent layers')
    ->expect('LaravelAwsOps\Telemetry')
    ->not->toUse([
        'Filament',
        'Livewire',
        'LaravelAwsOps\Filament',
        'LaravelAwsOps\Console',
        'LaravelAwsOps\Http',
        'LaravelAwsOps\Aws',
        'LaravelAwsOps\Apm',
        'LaravelAwsOps\Fleet',
        'LaravelAwsOps\Connections',
        'LaravelAwsOps\Agent',
        'LaravelAwsOps\Remote',
    ]);

/*
 * The ingest runs inside the host request: it only queues. The writer
 * runs on a worker, in WriteTelemetryBatch.
 */
arch('the ingest never writes during a request')
    ->expect('LaravelAwsOps\Telemetry\QueueIngest')
    ->not->toUse([
        'LaravelAwsOps\Contracts\TelemetryWriter',
        'LaravelAwsOps\Telemetry\NightOwlWriter',
        'NightOwl\Agent\RecordWriter',
    ]);

/*
 * The agent runs on hosts without Filament, Livewire or the AWS SDK. Its
 * code, the signing primitives, the console's agent client and the
 * commands never touch the console UI or the AWS read/write layers.
 * SensitiveKeys and LogRedactor stay allowed: plain classes, no SDK.
 * Apm (NightOwl SQL over the host's own connections) is an agent collector
 * since Sprint 8, so it is a subject here: the agent may use it, and it
 * stays off the same layers.
 * The AWS SDK itself (Aws\) is enforced by 'names the AWS SDK only in the
 * AWS layer' below, which scans these namespaces too: as an arch target,
 * Pest would load the whole SDK and add about a minute to the gate.
 */
arch('the agent, signing, the agent client and commands stay off the console and AWS layers')
    ->expect([
        'LaravelAwsOps\Agent',
        'LaravelAwsOps\Signing',
        'LaravelAwsOps\Remote',
        'LaravelAwsOps\Commands',
        'LaravelAwsOps\Apm',
    ])
    ->not->toUse([
        'Filament',
        'Livewire',
        'LaravelAwsOps\Filament',
        'LaravelAwsOps\Aws',
        'LaravelAwsOps\Console',
        'LaravelAwsOps\Http',
        'LaravelAwsOps\Cache',
        'LaravelAwsOps\Database',
        'LaravelAwsOps\Queues',
        'LaravelAwsOps\Ecs',
        'LaravelAwsOps\Costs',
        'LaravelAwsOps\Alarms',
        'LaravelAwsOps\Metrics',
        'LaravelAwsOps\GitHub',
        'LaravelAwsOps\Fleet',
        'LaravelAwsOps\Connections',
        'LaravelAwsOps\Models\OpsApp',
    ]);

/*
 * A paired app keeps its own NightOwl data: the console reads it only
 * through the app's signed agent API, never a NightOwl connection here.
 */
arch('a paired app\'s APM is read only through its agent')
    ->expect('LaravelAwsOps\Connections\RemoteConnection')
    ->not->toUse([
        'LaravelAwsOps\Apm\NightOwlDatabase',
        'LaravelAwsOps\Apm\OverviewRead',
        'LaravelAwsOps\Apm\RequestsRead',
        'LaravelAwsOps\Apm\IssuesRead',
        'LaravelAwsOps\Apm\BreakdownRead',
        'LaravelAwsOps\Apm\IssueStatus',
        'Illuminate\Support\Facades\DB',
    ]);

/*
 * No APM read selects request headers, payloads, the response body, the
 * user or their IP: only SQL string literals are scanned, so a docblock
 * that names user_id is not a hit.
 */
it('selects no headers, payloads, user or IP in any APM read', function (): void {
    $pattern = '/\b(?:headers|headers_z|request_headers|payload|payload_z|response_body|ip|ip_address|user_id)\b/i';
    $hits = static function (string $source) use ($pattern): array {
        $found = [];

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match($pattern, $token[1]) === 1) {
                $found[] = $token[1];
            }
        }

        return $found;
    };

    expect($hits('<?php $sql = "SELECT r.headers FROM x";'))->not->toBe([]);

    foreach (['OverviewRead', 'RequestsRead', 'IssuesRead', 'BreakdownRead', 'Rollups', 'Breakdown'] as $class) {
        $file = dirname(__DIR__)."/src/Apm/{$class}.php";

        expect($hits((string) file_get_contents($file)))->toBe([], "{$class} selects a forbidden column");
    }
});

it('ships no legacy module names', function (): void {
    $pattern = '/INFRA_OPS_|infra-ops::|config\([\'"]infra-ops/';
    $files = PackageFiles::phpFiles(['src', 'config', 'resources', 'routes']);
    $offending = PackageFiles::matching($files, $pattern);

    expect($files)->toContain(PackageFiles::path('config/ops.php'))
        ->toContain(PackageFiles::path('routes/ops-console.php'))
        ->toContain(PackageFiles::path('resources/views/pages/secrets.blade.php'))
        ->and($offending)->toBe([], 'Legacy module names in: '.implode(', ', $offending));

    foreach (['env("INFRA_OPS_PATH")', "view('infra-ops::page')", "config('infra-ops.aws')"] as $sample) {
        expect(preg_match($pattern, $sample))->toBe(1, "the pattern misses {$sample}");
    }

    expect(preg_match($pattern, "config('ops.aws')"))->toBe(0)
        ->and(preg_match($pattern, "view('ops::page')"))->toBe(0)
        ->and(preg_match($pattern, 'OPS_AWS_HOSTING_APP'))->toBe(0)
        // The platform's existing table names stay documented (ops.tables.*).
        ->and(preg_match($pattern, 'infra_ops_audit'))->toBe(0);
});

it('reaches the write client only through the hosting app', function (): void {
    $files = PackageFiles::phpFiles(['src', 'config', 'resources', 'routes']);
    $within = static fn (string $file, array $allowed): bool => array_filter(
        $allowed,
        static fn (string $path): bool => $file === PackageFiles::path($path) || str_starts_with($file, PackageFiles::path($path).'/'),
    ) !== [];

    $operationsFor = PackageFiles::matching($files, '/\boperationsFor\(/');
    $hostingOperations = PackageFiles::matching($files, '/\bhostingOperations\(/');

    expect($operationsFor)->toBe([PackageFiles::path('src/Aws/AwsClientFactory.php'), PackageFiles::path('src/Aws/AwsResolver.php')])
        ->and(array_values(array_filter($hostingOperations, static fn (string $file): bool => ! $within($file, ['src/Aws/AwsResolver.php', 'src/Actions', 'src/Secrets']))))
        ->toBe([], 'hostingOperations() called outside AwsResolver, src/Actions and src/Secrets')
        // Not vacuous: the writers do call it.
        ->and($hostingOperations)->toContain(PackageFiles::path('src/Aws/AwsResolver.php'))
        ->toContain(PackageFiles::path('src/Actions/NodeActions.php'))
        ->toContain(PackageFiles::path('src/Secrets/SecretEditor.php'));
});

it('names the AWS SDK only in the AWS layer', function (): void {
    $pattern = '/(?<![\w\\\\])\\\\?Aws\\\\/';
    $allowed = [
        PackageFiles::path('src/Support/Requirements.php'), // class name as a string, never loaded
        PackageFiles::path('src/Logs/LogsInsights.php'), // type-hints the app's CloudWatchLogsClient in await()
    ];
    $files = array_values(array_filter(
        PackageFiles::phpFiles(['src', 'config', 'database', 'routes']),
        static fn (string $file): bool => ! str_starts_with($file, PackageFiles::path('src/Aws/'))
            && ! in_array($file, $allowed, true),
    ));
    $offending = PackageFiles::matching($files, $pattern);

    expect($files)->toContain(PackageFiles::path('src/OpsServiceProvider.php'))
        // The agent, signing, the agent client and commands are covered.
        ->toContain(PackageFiles::path('src/Agent/SecretScrubber.php'))
        ->toContain(PackageFiles::path('src/Signing/HttpMessageSignature.php'))
        ->toContain(PackageFiles::path('src/Remote/AgentClient.php'))
        ->toContain(PackageFiles::path('src/Commands/KeysCommand.php'))
        ->and($offending)->toBe([], 'AWS SDK named outside src/Aws in: '.implode(', ', $offending))
        ->and(preg_match($pattern, 'use Aws\Result;'))->toBe(1)
        ->and(preg_match($pattern, '\Aws\Result $r'))->toBe(1)
        ->and(preg_match($pattern, 'use LaravelAwsOps\Aws\AwsApps;'))->toBe(0)
        ->and(preg_match($pattern, 'UnknownAwsApp'))->toBe(0);
});

it('declares strict types in every PHP file', function (): void {
    $files = PackageFiles::phpFiles(['src', 'config', 'database', 'routes', 'tests']);
    $files[] = dirname(__DIR__).'/rector.php';

    $offending = array_values(array_filter(
        $files,
        static fn (string $file): bool => preg_match('/\A<\?php\s+declare\(strict_types=1\);/', (string) file_get_contents($file)) !== 1,
    ));

    expect($files)->not->toBeEmpty()
        ->and($offending)->toBe([], 'Missing strict types in: '.implode(', ', $offending));
});

it('keeps migrations additive only', function (): void {
    $files = PackageFiles::phpFiles(['database/migrations']);
    $offending = PackageFiles::matching($files, '/\b(drop\w*|rename\w*|truncate)\s*\(|->change\s*\(/i');

    expect($files)->not->toBeEmpty()
        ->and($offending)->toBe([], 'Destructive schema call in: '.implode(', ', $offending));
});

it('declares no global functions or constants outside tests/Pest.php', function (): void {
    $pattern = '/^(?:function\s+&?\w+\s*\(|const\s+\w+\s*=|define\s*\()/m';
    $files = array_values(array_filter(
        PackageFiles::phpFiles(['tests']),
        static fn (string $file): bool => $file !== PackageFiles::path('tests/Pest.php'),
    ));
    $offending = PackageFiles::matching($files, $pattern);

    expect($files)->toContain(PackageFiles::path('tests/Feature/OperatorsTest.php'))
        ->and($offending)->toBe([], 'Global functions or constants in: '.implode(', ', $offending))
        ->and(preg_match($pattern, "<?php\nfunction helper(): void {}\n"))->toBe(1)
        ->and(preg_match($pattern, "<?php\nconst KEYS = [];\n"))->toBe(1)
        ->and(preg_match($pattern, '    public function helper(): void {}'))->toBe(0)
        ->and(preg_match($pattern, "    it('x', function (): void {});"))->toBe(0);
});

/*
 * The read layer's collectors read one app with that app's clients: they
 * depend on AwsApp/AwsAppClients/AwsRead, support, contracts and each
 * other, never on the factory, the resolver or the app registry, and never
 * on the container (except ReadOnlyRedis, which binds one instance per
 * Redis connection).
 */
$collectorNamespaces = ['Ecs', 'Logs', 'Metrics', 'Database', 'Cache', 'Redis', 'Queues', 'Alarms', 'Costs'];

$collectorContainerPattern = '/(?<![\w$>:\\\\])(?:app|resolve)\(|\bApp::|\bContainer::/';

/** Whether a collector file may import $import (a top-of-file use statement's target). */
$collectorImportAllowed = static function (string $import, string $file) use ($collectorNamespaces): bool {
    $siblings = implode('|', $collectorNamespaces);
    $allowed = [
        '/^LaravelAwsOps\\\\Aws\\\\(?:AwsApp|AwsAppClients|AwsRead)$/',
        '/^LaravelAwsOps\\\\(?:Support|Contracts)\\\\\w+$/',
        "/^LaravelAwsOps\\\\(?:{$siblings})\\\\\\w+$/",
        '/^Illuminate\\\\Support\\\\Facades\\\\(?:Cache|Log)$/',
        '/^Illuminate\\\\Support\\\\Number$/',
        '/^Carbon\\\\\w+$/',
        '/^Brick\\\\Math\\\\\w+$/',
        '/^\w+$/',
    ];
    $byFile = [
        'src/Logs/LogsInsights.php' => ['/^Aws\\\\[\w\\\\]+$/'],
        'src/Redis/ReadOnlyRedis.php' => ['/^Illuminate\\\\Redis\\\\[\w\\\\]+$/', '/^Illuminate\\\\Contracts\\\\Foundation\\\\Application$/'],
    ];

    foreach ($byFile as $relative => $patterns) {
        if ($file === PackageFiles::path($relative)) {
            array_push($allowed, ...$patterns);
        }
    }

    foreach ($allowed as $pattern) {
        if (preg_match($pattern, $import) === 1) {
            return true;
        }
    }

    return false;
};

/** The targets of a source's top-of-file use statements (a grouped use stays whole, so it is never allowed). */
$collectorImports = static function (string $source): array {
    preg_match_all('/^use\s+(?:function\s+|const\s+)?([^;]+?)(?:\s+as\s+\w+)?;/m', $source, $matches);

    return array_map('trim', $matches[1]);
};

arch('the read layer uses neither Filament nor Livewire')
    ->expect(array_map(static fn (string $namespace): string => "LaravelAwsOps\\{$namespace}", $collectorNamespaces))
    ->not->toUse(['Filament', 'Livewire']);

it('keeps collectors on per-app clients, config, support and contracts', function () use ($collectorNamespaces, $collectorImportAllowed, $collectorImports): void {
    $files = PackageFiles::phpFiles(array_map(static fn (string $namespace): string => "src/{$namespace}", $collectorNamespaces));

    expect($files)->toContain(PackageFiles::path('src/Costs/CostExplorer.php'))
        ->toContain(PackageFiles::path('src/Ecs/NodeHealth.php'));

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        $rejected = array_values(array_filter($collectorImports($source), static fn (string $import): bool => ! $collectorImportAllowed($import, $file)));

        expect($rejected)->toBe([], "{$file} imports ".implode(', ', $rejected))
            ->and(preg_match('/\b(?:AwsClientFactory|AwsResolver|AwsApps)\b/', $source))->toBe(0, "{$file} reaches past its app's clients");
    }
});

it('keeps collectors off the container, except ReadOnlyRedis', function () use ($collectorNamespaces, $collectorContainerPattern): void {
    $files = PackageFiles::phpFiles(array_map(static fn (string $namespace): string => "src/{$namespace}", $collectorNamespaces));

    expect(PackageFiles::matching($files, $collectorContainerPattern))->toBe([PackageFiles::path('src/Redis/ReadOnlyRedis.php')]);
});

it('self-checks the collector boundary rules', function () use ($collectorImportAllowed, $collectorImports, $collectorContainerPattern): void {
    $file = PackageFiles::path('src/Queues/QueueDepths.php');
    $imports = $collectorImports("<?php\n\nuse LaravelAwsOps\\Aws\\AwsClientFactory;\nuse Filament\\Notifications\\Notification;\nuse Illuminate\\Support\\Facades\\Redis;\nuse LaravelAwsOps\\Aws\\AwsAppClients;\nuse Carbon\\CarbonImmutable;\nuse Closure;\n");

    expect($imports)->toBe(['LaravelAwsOps\\Aws\\AwsClientFactory', 'Filament\\Notifications\\Notification', 'Illuminate\\Support\\Facades\\Redis', 'LaravelAwsOps\\Aws\\AwsAppClients', 'Carbon\\CarbonImmutable', 'Closure'])
        ->and($collectorImportAllowed('LaravelAwsOps\\Aws\\AwsClientFactory', $file))->toBeFalse()
        ->and($collectorImportAllowed('Filament\\Notifications\\Notification', $file))->toBeFalse()
        ->and($collectorImportAllowed('Illuminate\\Support\\Facades\\Redis', $file))->toBeFalse()
        ->and($collectorImportAllowed('LaravelAwsOps\\Aws\\AwsAppClients', $file))->toBeTrue()
        ->and($collectorImportAllowed('Carbon\\CarbonImmutable', $file))->toBeTrue()
        ->and($collectorImportAllowed('Closure', $file))->toBeTrue()
        ->and($collectorImportAllowed('Aws\\Result', $file))->toBeFalse()
        ->and($collectorImportAllowed('Aws\\Result', PackageFiles::path('src/Logs/LogsInsights.php')))->toBeTrue()
        ->and(preg_match($collectorContainerPattern, 'the app (its id)'))->toBe(0)
        ->and(preg_match($collectorContainerPattern, 'app(Foo::class)'))->toBe(1);
});
