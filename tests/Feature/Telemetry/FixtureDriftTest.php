<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Telemetry\QueueIngest;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;
use LaravelAwsOps\Tests\Support\TelemetryProbeJob;

/*
 * The committed fixtures under tests/Fixtures/Telemetry are what the
 * installed Nightwatch sends. Each is produced here from a real execution;
 * the drift case compares the shapes so a Nightwatch upgrade that changes
 * them fails loudly, and with OPS_TELEMETRY_RECORD_FIXTURES=1 the recording
 * case rewrites the files.
 */

uses(InteractsWithTelemetry::class);

afterEach(fn () => $this->flushTelemetry());

beforeEach(function (): void {
    /** Config shared by recording and comparing: no machine names in a fixture. */
    $nightwatch = [
        'nightwatch.server' => 'fixture-server',
        'nightwatch.deployment' => 'fixture-deploy',
    ];

    /**
     * Produce one fixture's batch through the installed Nightwatch.
     *
     * @return list<array<string, mixed>>
     */
    $this->produce = function (string $name) use ($nightwatch): array {
        $test = $this;

        if ($name === 'job') {
            $test->bootTelemetry($nightwatch);
            TelemetryProbeJob::dispatch()->onConnection('database')->onQueue('default');

            // Only the worker's execution: drop what this test process recorded.
            app(QueueIngest::class)->flush();

            // A real worker cycle, as in SelfExclusionTest: Nightwatch configures
            // itself for jobs from CommandStarting('queue:work').
            $kernel = app(ConsoleKernel::class);
            $kernel->rerouteSymfonyCommandEvents();
            $kernel->setArtisan(null);

            expect(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true]))->toBe(0);

            $batches = array_values(array_filter(
                $test->pushedBatches(),
                static fn (array $batch): bool => in_array('job-attempt', array_column($batch, 't'), true),
            ));

            expect($batches)->toHaveCount(1);

            return $batches[0];
        }

        $test->bootTelemetry($nightwatch, request: true);

        Route::get('/fixture', static function () use ($name): string {
            match ($name) {
                'request' => null,
                'query' => [DB::connection('testing')->select('select 1'), DB::connection('testing')->select('select 2')],
                'exception' => report(new RuntimeException('fixture')),
                'cache' => (static function (): void {
                    Cache::store('array')->get('fixture-key'); // miss
                    Cache::store('array')->put('fixture-key', 'fixture-value', 60); // write
                    Cache::store('array')->get('fixture-key'); // hit
                })(),
                'outgoing-request' => (static function (): void {
                    Http::fake(['example.test/*' => Http::response('pong')]);
                    Http::get('https://example.test/ping');
                })(),
            };

            return 'ok';
        });

        // Only the request's own records: drop the harness's setup queries.
        app(QueueIngest::class)->flush();

        $test->get('/fixture')->assertOk();

        $batches = $test->pushedBatches();

        expect($batches)->toHaveCount(1);

        return $batches[0];
    };

    $this->path = static fn (string $name): string => dirname(__DIR__, 2)."/Fixtures/Telemetry/{$name}.json";

    /**
     * The package root replaced by /app and this machine's name by
     * fixture-host, so a fixture holds no local path or host. Keys and record
     * types are untouched.
     */
    $anonymise = static function (mixed $value) use (&$anonymise): mixed {
        if (is_array($value)) {
            return array_map($anonymise, $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        $host = gethostname();
        $value = str_replace(dirname(__DIR__, 3), '/app', $value);

        return is_string($host) && $host !== '' ? str_replace($host, 'fixture-host', $value) : $value;
    };
    $this->anonymise = $anonymise;

    /**
     * The sorted record types, and per type the sorted key set.
     *
     * @param  list<array<string, mixed>>  $records
     * @return array{types: list<string>, keys: array<string, list<string>>}
     */
    $this->shape = static function (array $records): array {
        $types = array_map(static fn (array $r): string => (string) $r['t'], $records);
        sort($types);

        $keys = [];
        foreach ($records as $record) {
            $keys[$record['t']] = array_values(array_unique([...($keys[$record['t']] ?? []), ...array_keys($record)]));
        }

        foreach ($keys as $type => $set) {
            sort($set);
            $keys[$type] = $set;
        }
        ksort($keys);

        return ['types' => $types, 'keys' => $keys];
    };
});

it('has every fixture as a JSON list holding its root type', function (string $name, array $types): void {
    expect(is_file(($this->path)($name)))->toBeTrue("{$name}.json is missing");

    $fixture = json_decode((string) file_get_contents(($this->path)($name)), true, flags: JSON_THROW_ON_ERROR);

    expect($fixture)->toBeArray()->not->toBeEmpty()
        ->and(array_is_list($fixture))->toBeTrue();

    foreach ($fixture as $record) {
        expect($record['t'] ?? null)->toBeString()
            ->and($record['trace_id'] ?? null)->toBeString();
    }

    foreach ($types as $type) {
        expect(array_column($fixture, 't'))->toContain($type);
    }
})->with([
    'request' => ['request', ['request']],
    'query' => ['query', ['request', 'query']],
    'job' => ['job', ['job-attempt']],
    'exception' => ['exception', ['exception']],
    'cache' => ['cache', ['cache-event']],
    'outgoing-request' => ['outgoing-request', ['outgoing-request']],
]);

it('matches what the installed Nightwatch records', function (string $name): void {
    $live = ($this->shape)(($this->produce)($name));

    /** @var list<array<string, mixed>> $fixture */
    $fixture = json_decode((string) file_get_contents(($this->path)($name)), true, flags: JSON_THROW_ON_ERROR);
    $recorded = ($this->shape)($fixture);

    expect($live['types'])->toBe($recorded['types'], "{$name}: the record types differ");

    foreach ($live['keys'] as $type => $keys) {
        $missing = array_values(array_diff($recorded['keys'][$type] ?? [], $keys));
        $added = array_values(array_diff($keys, $recorded['keys'][$type] ?? []));

        expect([$missing, $added])->toBe([[], []], sprintf(
            '%s: %s keys differ (no longer sent: %s; new: %s)',
            $name,
            $type,
            implode(', ', $missing) ?: 'none',
            implode(', ', $added) ?: 'none',
        ));
    }
})->with(['request', 'query', 'job', 'exception', 'cache', 'outgoing-request']);

it('holds no secrets or machine details', function (string $name): void {
    $contents = (string) file_get_contents(($this->path)($name));
    $fixture = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

    $keys = [];
    array_walk_recursive($fixture, static function (mixed $value, int|string $key) use (&$keys): void {
        $keys[] = (string) $key;
    });

    expect($contents)->not->toContain('/home/')
        ->and(str_contains($contents, dirname(__DIR__, 3)))->toBeFalse();

    foreach (['password', 'token', 'Authorization', 'secret'] as $secret) {
        expect(array_filter($keys, static fn (string $key): bool => stripos($key, $secret) !== false))->toBe([], "{$name}: a {$secret} key")
            ->and(stripos($contents, $secret))->toBeFalse("{$name}: a {$secret} value");
    }

    preg_match_all('/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/', $contents, $ips);
    expect(array_values(array_diff(array_unique($ips[0]), ['127.0.0.1'])))->toBe([], "{$name}: an IPv4 address other than 127.0.0.1");

    $host = gethostname();
    if (is_string($host) && $host !== '') {
        expect(str_contains($contents, $host))->toBeFalse("{$name}: the machine name");
    }

    foreach ($fixture as $record) {
        if (array_key_exists('server', $record)) {
            expect($record['server'])->toBe('fixture-server');
        }

        if (array_key_exists('deploy', $record)) {
            expect($record['deploy'])->toBe('fixture-deploy');
        }
    }
})->with(['request', 'query', 'job', 'exception', 'cache', 'outgoing-request']);

it('records the fixtures when OPS_TELEMETRY_RECORD_FIXTURES=1', function (string $name): void {
    if (getenv('OPS_TELEMETRY_RECORD_FIXTURES') !== '1') {
        $this->markTestSkipped('OPS_TELEMETRY_RECORD_FIXTURES is not 1: the fixtures are only re-recorded on request (see tests/Fixtures/Telemetry/README.md).');
    }

    file_put_contents(
        ($this->path)($name),
        json_encode(($this->anonymise)(($this->produce)($name)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
    );

    expect(is_file(($this->path)($name)))->toBeTrue();
})->with(['request', 'query', 'job', 'exception', 'cache', 'outgoing-request']);
