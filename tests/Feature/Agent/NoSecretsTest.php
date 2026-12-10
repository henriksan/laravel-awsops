<?php

declare(strict_types=1);

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LaravelAwsOps\Agent\Http\Middleware\RequireScope;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\Readers\HorizonReader;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Apm\BreakdownRead;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\RequestsRead;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;
use LaravelAwsOps\Tests\Support\SensitiveValues;

uses(InteractsWithAgent::class);

/*
 * Every agent answer, refusals included, is checked against an oracle
 * (SensitiveValues) that is independent of the scrubber. Every planted
 * value contains SECRET, and bare SECRET is in the oracle's list, so a
 * partial leak is caught too. Two positive controls show neither the
 * oracle nor the scrubber passes vacuously.
 */

/** The planted config values, by config key. */
$plantedConfig = [
    'database.connections.testing.password' => SECRET.'-db',
    'services.stripe.secret' => SECRET.'-stripe',
    'mail.mailers.smtp.password' => SECRET.'-mail',
    'services.acme.banana_code' => SECRET.'-banana',
    'services.acme.secret' => 'zebra-crossing-seventy',
];

/** The planted environment values, by name. */
$plantedEnv = [
    'AWS_SECRET_ACCESS_KEY' => SECRET.'-aws',
    'ACME_API_TOKEN' => SECRET.'-env-token',
    'ACME_BANANA_CODE' => SECRET.'-env-banana',
];

/** The values the leak-control route answers with, inside and outside the group. */
$leakPayload = static fn () => response()->json(['values' => [config('app.key'), SECRET.'-db', SECRET.'-banana']]);

/** A failed_jobs table (uuid schema) on the test connection, used by queue.failer. */
$useFailedJobsTable = static function (): void {
    Schema::create('failed_jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });

    config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs']);
    app()->forgetInstance('queue.failer');
};

/** One failed job with SECRET in its payload and its exception message; its id. */
$failJob = static fn (): string => (string) app('queue.failer')->log(
    'sync',
    'default',
    json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['note' => SECRET.'-payload']]),
    new RuntimeException(SECRET.'-exception'),
);

/**
 * This app's APM, faked with SECRET planted in every kind of text the reads
 * return, each behind a masked pattern or a configured header or field.
 */
$plantApm = static function (): void {
    config()->set([
        'ops.apm.connection' => 'nightowl',
        'ops.apm.environments' => ['shop'],
        'ops.apm.redact' => ['headers' => ['X-Shop-Key'], 'fields' => ['shop_pin']],
        'nightwatch.redact_payload_fields' => ['_token'],
        'nightowl.capture.redact_response_fields' => 'session_secret',
    ]);

    ApmFakes::overview(static fn (ApmScope $scope): array => ApmFakes::overviewData($scope, [
        'slowest_routes' => [['route' => 'GET /pay?token='.SECRET, 'calls' => 1, 'p95_ms' => 1.0]],
        'slowest_queries' => [['sql' => "select * from users where password = '".SECRET."-db'", 'calls' => 1, 'total_ms' => 1.0, 'p95_ms' => 1.0]],
    ]));

    app()->instance(RequestsRead::class, new class extends RequestsRead
    {
        public function __construct() {}

        public function routes(ApmScope $scope): ReadOutcome
        {
            return ReadOutcome::ok([['hash' => md5('GET /pay'), 'route' => 'GET /pay?token='.SECRET, 'calls' => 1]]);
        }

        public function route(ApmScope $scope, string $hash): ReadOutcome
        {
            return ReadOutcome::ok([
                'route' => 'GET /pay',
                'totals' => ['call_count' => 1],
                'series' => [],
                'recent' => [['at' => '2026-11-24 12:30:05', 'trace' => ApmFakes::Trace, 'method' => 'GET', 'url' => '/cb?access_token='.SECRET, 'status' => 200]],
            ]);
        }

        public function timeline(string $environment, string $trace): ReadOutcome
        {
            $labels = [
                'Authorization: Bearer '.SECRET,
                'X-Shop-Key: '.SECRET,
                '{"shop_pin":"'.SECRET.'"}',
                '{"_token":"'.SECRET.'"}',
                '{"session_secret":"'.SECRET.'"}',
                "select 1 from users where password = '".SECRET."-db'",
            ];

            return ReadOutcome::ok([
                'request' => ['url' => '/cb?access_token='.SECRET, 'phases' => []],
                'events' => array_map(static fn (string $label, int $n): array => ['offset_ms' => (float) $n, 'type' => 'log', 'label' => $label, 'detail' => null], $labels, array_keys($labels)),
                'truncated' => false,
            ]);
        }
    });

    app()->instance(IssuesRead::class, new class extends IssuesRead
    {
        public function __construct() {}

        public function issues(ApmScope $scope, ?string $status): ReadOutcome
        {
            return ReadOutcome::ok([['id' => 7, 'status' => 'open', 'message' => "'api_key' => '".SECRET."'"]]);
        }

        public function issue(ApmScope $scope, int $id): ReadOutcome
        {
            return ReadOutcome::ok([
                'issue' => ['id' => 7, 'status' => 'open', 'message' => "'api_key' => '".SECRET."'"],
                'stack_trace' => '#0 src/Pay.php(9): charge(password='.SECRET.')',
                'activity' => [['at' => '2026-11-24 12:40:00', 'who' => 'Bearer '.SECRET, 'action' => 'status_changed', 'from' => 'resolved', 'to' => 'open'], ['at' => '2026-11-24 12:41:00', 'who' => 'ops', 'action' => 'assigned', 'from' => 'Bearer '.SECRET, 'to' => 'X-Shop-Key: '.SECRET]],
            ]);
        }
    });

    app()->instance(BreakdownRead::class, new class extends BreakdownRead
    {
        public function __construct() {}

        public function read(ApmScope $scope, Breakdown $breakdown): ReadOutcome
        {
            return ReadOutcome::ok(['series' => [], 'totals' => ['call_count' => 1], 'rows' => [['name' => 'session:token='.SECRET, 'detail' => null, 'calls' => 1]]]);
        }
    });
};

beforeEach(function () use ($plantedConfig, $plantedEnv, $useFailedJobsTable, $failJob, $leakPayload): void {
    $this->bootAgent(config: [
        'app.debug' => true,
        'ops.secrets.sensitive_patterns' => [...$this->freshOpsConfig()['secrets']['sensitive_patterns'], 'BANANA'],
        'ops.agent.cache_store' => 'array',
        'ops.agent.rate_limit' => 10_000,
        'cache.default' => 'array',
        'cache.limiter' => 'array',
        ...$plantedConfig,
    ]);

    foreach ($plantedEnv as $name => $value) {
        $this->setOpsEnv($name, $value);
    }

    app(SettingsStore::class)->set(InfraModeClient::TokenKey, SECRET.'-github');
    config()->set('ops.agent.deploy_commit', SECRET);

    $useFailedJobsTable();
    $this->failedJobs = [$failJob(), $failJob(), $failJob()];
    Queue::fake();

    $mutex = new CacheEventMutex(app('cache'));
    $curl = new ScheduledEvent($mutex, 'curl https://u:'.SECRET.'@h');
    $curl->exitCode = 7;
    event(new ScheduledTaskFailed($curl, new RuntimeException(SECRET.'-schedule')));

    Requirements::detectHorizonUsing(static fn (): bool => true);
    app()->instance(HorizonReader::Masters, new class
    {
        public function all(): never
        {
            throw new RuntimeException(SECRET.'-horizon');
        }
    });

    // Redis INFO for the cache read; the default store becomes Redis only for that call.
    config()->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'cache']);
    $this->fakeRedisConnection('cache', [
        'info server' => ['redis_version' => '7.2.4', 'uptime_in_seconds' => '1', 'config_file' => '/etc/'.SECRET],
        'info memory' => ['used_memory' => '1', 'used_memory_peak' => '1', 'maxmemory' => '0', 'maxmemory_policy' => 'noeviction'],
        'info stats' => ['keyspace_hits' => '1', 'keyspace_misses' => '1', 'evicted_keys' => '0', 'expired_keys' => '0'],
        'info clients' => ['connected_clients' => '1'],
        'dbsize' => 1,
    ]);

    Route::prefix('ops-agent/v1/test')->middleware('ops-agent')->group(static function () use ($leakPayload): void {
        Route::middleware(RequireScope::for(Scope::Read))->group(static function () use ($leakPayload): void {
            Route::get('boom', static fn () => throw new RuntimeException(SECRET.'-boom'));
            Route::get('leak', $leakPayload);
        });
    });
    Route::get('leak-control', $leakPayload);
    Route::getRoutes()->refreshNameLookups();

    // An agent run, queued with a configured secret in its arguments, that
    // printed every planted value bare.
    $queued = $this->agentPost('v1/artisan', ['command' => 'about --only='.SECRET.'-db']);
    $queued->assertStatus(202);
    $this->run = ArtisanRun::query()->findOrFail($queued->json('data.run'));
    $this->run->forceFill(['output' => implode("\n", [
        ...array_values($plantedConfig),
        ...array_values($plantedEnv),
        'password='.SECRET.'-run',
        // An exception message that carries a configured secret: the
        // run's own text is not configured, so only the secret inside it
        // is masked by value.
        'Error: '.SECRET.'-env-token-exception-run',
    ])])->save();
    $this->queuedResponse = $queued;
});

/**
 * The oracle's list for this test: configured and env secrets, bare SECRET,
 * both sides' secret keys (base64 and hex), the app key and every plant.
 *
 * @return list<string>
 */
$oracle = static function (KeyPair $consoleKey) use ($plantedConfig, $plantedEnv): array {
    $agentSecret = (string) app(AppKeys::class)->current()?->exportSecretKey();
    $consoleSecret = $consoleKey->exportSecretKey();

    return SensitiveValues::collect([
        SECRET,
        $agentSecret,
        bin2hex((string) base64_decode($agentSecret, true)),
        $consoleSecret,
        bin2hex((string) base64_decode($consoleSecret, true)),
        (string) config('app.key'),
        'zebra-crossing-seventy',
        ...array_values($plantedConfig),
        ...array_values($plantedEnv),
        SECRET.'-github',
    ]);
};

it('returns no env value, secret or token from any endpoint', function () use ($oracle, $plantApm): void {
    /** @var array<string, TestResponse> $responses */
    $responses = ['POST artisan (queued in setup)' => $this->queuedResponse];
    [$retry, $forget] = $this->failedJobs;

    foreach (['health', 'queues', 'database', 'schedule', 'horizon', 'app'] as $read) {
        $responses["GET {$read}"] = $this->agentGet("v1/{$read}")->assertOk();
    }

    config()->set('cache.default', 'redis');
    $responses['GET cache'] = $this->agentGet('v1/cache')->assertOk()->assertJsonPath('state', 'ok');
    config()->set('cache.default', 'array');

    Cache::put('report:1', SECRET.'-cached');
    $responses['POST retry'] = $this->agentPost("v1/queues/failed/{$retry}/retry", [])->assertOk();
    $responses['POST retry unknown'] = $this->agentPost('v1/queues/failed/'.Str::uuid().'/retry', [])->assertNotFound();
    $responses['POST forget'] = $this->agentPost("v1/queues/failed/{$forget}/forget", [])->assertOk();
    $responses['POST forget unknown'] = $this->agentPost('v1/queues/failed/'.Str::uuid().'/forget', [])->assertNotFound();
    $responses['POST cache/forget'] = $this->agentPost('v1/cache/forget', ['key' => 'report:1'])->assertOk();
    $responses['POST cache/forget reserved'] = $this->agentPost('v1/cache/forget', ['key' => 'ops-agent:nonce:x'])->assertStatus(422);
    $responses['POST cache/forget secret key'] = $this->agentPost('v1/cache/forget', ['key' => SECRET.'-db'])->assertOk();
    $responses['POST artisan echo'] = $this->agentPost('v1/artisan', ['command' => 'zebra-crossing-seventy'])->assertStatus(422);
    $responses['POST artisan secret name'] = $this->agentPost('v1/artisan', ['command' => SECRET.'-db'])->assertStatus(422);
    $responses['POST artisan refused'] = $this->agentPost('v1/artisan', ['command' => 'db:wipe --password='.SECRET.'-db'])->assertStatus(422);
    $responses['POST artisan malformed'] = $this->agentPost('v1/artisan', '{"command": "'.SECRET)->assertStatus(422);
    $responses['GET artisan/{run}'] = $this->agentGet('v1/artisan/'.$this->run->id)->assertOk();
    $responses['GET artisan/{unknown}'] = $this->agentGet('v1/artisan/999999')->assertNotFound();

    // APM: every endpoint over planted NightOwl text, and its refusals.
    $plantApm();
    foreach ([
        'v1/apm/context',
        'v1/apm/overview',
        'v1/apm/requests',
        'v1/apm/routes/'.md5('GET /pay'),
        'v1/apm/issues',
        'v1/apm/issues/7',
        'v1/apm/timeline/'.ApmFakes::Trace,
        'v1/apm/breakdown?'.http_build_query(['type' => 'cache']),
    ] as $path) {
        $responses["GET {$path}"] = $this->agentGet($path)->assertOk()->assertJsonPath('state', 'ok');
    }
    $responses['GET apm refused'] = $this->agentGet('v1/apm/overview?'.http_build_query(['range' => '1y']))->assertStatus(422);
    config()->set('ops.agent.scopes', ['read']);
    $responses['apm scope'] = $this->agentGet('v1/apm/overview')->assertStatus(403);
    config()->set('ops.agent.scopes', self::allScopes());

    // Refusal paths.
    $responses['unsigned'] = $this->getJson('/ops-agent/v1/health?q='.SECRET)->assertStatus(401);
    config()->set('ops.agent.scopes', ['apm']);
    $responses['scope'] = $this->agentGet('v1/queues')->assertStatus(403);
    $responses['act scope'] = $this->agentPost('v1/artisan', ['command' => 'about --only='.SECRET.'-db'])->assertStatus(403);
    config()->set('ops.agent.scopes', self::allScopes());

    // Pairing and key management: config key + one paired key.
    $code = $this->issuePairingCode();
    $paired = KeyPair::generate();
    $responses['POST pair wrong code'] = $this->agentPair($paired, 'ZZZZZ-ZZZZZ')->assertStatus(403);
    $responses['POST pair'] = $this->agentPair($paired, $code)->assertOk();
    $responses['POST pair used code'] = $this->agentPair(KeyPair::generate(), $code)->assertStatus(403);
    $responses['POST pairing/rotate'] = $this->agentPost('v1/pairing/rotate', ['public_key' => KeyPair::generate()->publicKeyBase64()], key: $paired)->assertStatus(409);
    $responses['POST pairing/retire'] = $this->agentPost('v1/pairing/retire', [], key: $paired)->assertOk();
    $responses['POST pairing/unpair'] = $this->agentPost('v1/pairing/unpair', [], key: $paired)->assertOk();
    $responses['POST pairing/unpair config key'] = $this->agentPost('v1/pairing/unpair', [])->assertStatus(403);

    config()->set('ops.agent.allowed_ips', ['10.0.0.0/8']);
    $responses['ip'] = $this->agentGet('v1/health')->assertNotFound();
    config()->set('ops.agent.allowed_ips', []);
    $responses['server error'] = $this->agentGet('v1/test/boom')->assertStatus(500);
    config()->set('ops.agent.rate_limit', 1);
    $responses['rate'] = $this->agentGet('v1/health')->assertStatus(429);
    config()->set('ops.agent.rate_limit', 10_000);
    $values = [...$oracle($this->consoleKey), $code, (string) PairingCodes::normalize($code)]; // before the key is forgotten
    app(SettingsStore::class)->forget(AppKeys::SettingKey);
    $responses['no key'] = $this->agentGet('v1/health')->assertStatus(503);

    expect($values)->toContain(SECRET);

    foreach ($responses as $label => $response) {
        expect(SensitiveValues::leaksIn($response, $values))->toBe([], "{$label} leaks")
            ->and((string) $response->baseResponse->getContent())->not->toContain(SECRET, "{$label} body has SECRET");

        foreach ($response->headers->all() as $name => $headerValues) {
            expect(implode("\n", array_map(strval(...), $headerValues)))->not->toContain(SECRET, "{$label} header {$name} has SECRET");
        }
    }
});

it('never returns a command\'s arguments or the values it printed', function () use ($plantedConfig, $plantedEnv): void {
    $response = $this->agentGet('v1/artisan/'.$this->run->id)->assertOk();
    $this->assertAgentSigned($response);
    $body = (string) $response->getContent();
    $output = (string) $response->json('data.output');

    expect($response->json('data.command'))->toBe('about')
        ->and($body)->not->toContain('--only')
        ->and(substr_count($output, SecretScrubber::Mask))->toBeGreaterThanOrEqual(9);

    foreach ([...array_values($plantedConfig), ...array_values($plantedEnv), SECRET.'-run', SECRET.'-exception-run', SECRET] as $value) {
        expect($body)->not->toContain($value);
    }
});

it('detects a leak when one exists', function () use ($oracle): void {
    $response = $this->get('/leak-control')->assertOk();

    expect(SensitiveValues::leaksIn($response, $oracle($this->consoleKey)))
        ->toContain((string) config('app.key'))
        ->toContain(SECRET.'-db')
        ->toContain(SECRET.'-banana');
});

it('masks the same payload inside the group', function () use ($oracle): void {
    $response = $this->agentGet('v1/test/leak');

    $response->assertOk()->assertExactJson(['values' => ['[redacted]', '[redacted]', '[redacted]']]);
    $this->assertAgentSigned($response);
    expect(SensitiveValues::leaksIn($response, $oracle($this->consoleKey)))->toBe([]);
});

it('collects what it should', function (): void {
    config()->set('services.acme.slash_token', SECRET.'/slash');

    $collected = SensitiveValues::collect();

    expect($collected)
        ->toContain(SECRET.'-db')
        ->toContain(SECRET.'-stripe')
        ->toContain(SECRET.'-banana')
        ->toContain(SECRET.'-aws')
        ->toContain(SECRET.'-env-banana')
        ->toContain((string) config('app.key'))
        ->toContain(SECRET.'/slash')
        ->toContain(SECRET.'\/slash');

    foreach ([...$this->freshOpsConfig()['secrets']['sensitive_patterns'], 'BANANA'] as $word) {
        expect($collected)->not->toContain($word);
    }

    // Positive control: without the custom pattern, the banana values are not sensitive.
    config()->set('ops.secrets.sensitive_patterns', $this->freshOpsConfig()['secrets']['sensitive_patterns']);

    expect(SensitiveValues::collect())->not->toContain(SECRET.'-banana')
        ->not->toContain(SECRET.'-env-banana')
        ->toContain(SECRET.'-db');
});

it('never returns the payload or the exception message of a failed job', function (): void {
    $response = $this->agentGet('v1/queues')->assertOk();
    $body = (string) $response->getContent();

    expect($response->json('data.failed.count'))->toBe(3)
        ->and($body)->not->toContain('-payload')
        ->not->toContain('-exception')
        ->not->toContain(SECRET);
});

it('returns a configured APM header when the config no longer names it (control)', function () use ($plantApm): void {
    $plantApm();
    config()->set('ops.apm.redact.headers', []);

    $body = (string) $this->agentGet('v1/apm/timeline/'.ApmFakes::Trace)->assertOk()->getContent();

    expect($body)->toContain('X-Shop-Key: '.SECRET)
        ->and($body)->not->toContain('Bearer '.SECRET);
});
