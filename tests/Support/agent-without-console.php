<?php

declare(strict_types=1);

/*
 * Boots an agent-only app in a process that cannot load Filament, Livewire
 * or the AWS SDK, sends signed requests to every agent endpoint through the
 * HTTP kernel and prints {"statuses": {path: status}, "blocked": [...]}.
 * In "control" mode it only tries to load Filament\PanelProvider and prints
 * {"blocked": [...]}, so the test can see the guard works.
 *
 * Run by tests/Feature/Agent/WithoutConsoleTest.php from the package root.
 * Closures only: tests declare no global functions.
 */

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\AgentSigner;
use Orchestra\Testbench\Foundation\Application as Testbench;

$root = dirname(__DIR__, 2);

/** @var ClassLoader $loader */
$loader = require $root.'/vendor/autoload.php';

$blocked = [];
$loader->unregister();
spl_autoload_register(static function (string $class) use ($loader, &$blocked): void {
    foreach (['Filament\\', 'Livewire\\', 'Aws\\'] as $prefix) {
        if (str_starts_with(ltrim($class, '\\'), $prefix)) {
            $blocked[] = $class;

            return;
        }
    }

    $loader->loadClass($class);
}, true, true);

if (($argv[1] ?? null) === 'control') {
    class_exists('Filament\PanelProvider');

    echo json_encode(['blocked' => array_values(array_unique($blocked))], JSON_THROW_ON_ERROR), "\n";

    exit(0);
}

$appKey = 'base64:'.base64_encode(random_bytes(32));

// Everything the app needs is set here: nothing inherited from the parent
// process (APP_KEY, Redis, a database) is used.
$app = Testbench::create(options: ['extra' => [
    'providers' => [OpsServiceProvider::class],
    'dont-discover' => ['*'],
    'env' => [
        'APP_ENV=testing',
        'APP_DEBUG=false',
        'APP_KEY='.$appKey,
        'OPS_AGENT_ENABLED=true',
        'OPS_CONSOLE_ENABLED=false',
        'DB_CONNECTION=sqlite',
        'DB_DATABASE=:memory:',
        'CACHE_STORE=array',
        'QUEUE_CONNECTION=null',
        'SESSION_DRIVER=array',
        'REDIS_CLIENT=phpredis',
    ],
]]);

$scopes = array_map(static fn (Scope $scope): string => $scope->value, Scope::cases());
$console = KeyPair::generate();

config()->set([
    'app.key' => $appKey,
    'database.default' => 'sqlite',
    'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
    'database.redis' => ['client' => 'phpredis', 'options' => ['prefix' => '']],
    'cache.default' => 'array',
    'cache.limiter' => 'array',
    'queue.default' => 'null',
    'queue.failed' => ['driver' => 'null'],
    'ops.agent.cache_store' => 'array',
    'ops.agent.scopes' => $scopes,
    'ops.agent.consoles' => [['public_key' => $console->publicKeyBase64(), 'scopes' => $scopes]],
]);

$exit = Artisan::call('migrate', ['--path' => $root.'/database/migrations', '--realpath' => true, '--force' => true]);

if ($exit !== 0) {
    fwrite(STDERR, Artisan::output());

    exit(1);
}

app(AppKeys::class)->create();

$kernel = $app->make(HttpKernel::class);

$send = static function (string $method, string $path, string $body = '', ?string $operator = null, ?KeyPair $key = null) use ($kernel, $console): int {
    $url = 'http://localhost/ops-agent/v1/'.$path;
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    // An act names an operator and carries the console's step-up claim.
    $stepUp = $operator === null ? null : 'totp:'.time();

    foreach (AgentSigner::headers($key ?? $console, $method, $url, $body, $operator, [], $stepUp) as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $request = Request::create($url, $method, [], [], [], $server, $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response->getStatusCode();
};

$statuses = [];

foreach (['health', 'queues', 'cache', 'database', 'schedule', 'horizon', 'app'] as $path) {
    $statuses[$path] = $send('GET', $path);
}

$statuses['cache/forget'] = $send('POST', 'cache/forget', (string) json_encode(['key' => 'report:1']), 'Operator One');

// Pair a second console key with a one-time code, then let it unpair itself.
$code = app(PairingCodes::class)->issue()->code;
$pairKey = KeyPair::generate();
$statuses['pair'] = $send('POST', 'pair', (string) json_encode([
    'code' => $code,
    'console_public_key' => $pairKey->publicKeyBase64(),
    'console_name' => 'Second console',
]), 'Operator One', $pairKey);
$statuses['pairing/unpair'] = $send('POST', 'pairing/unpair', '{}', 'Operator One', $pairKey);

echo json_encode(['statuses' => $statuses, 'blocked' => array_values(array_unique($blocked))], JSON_THROW_ON_ERROR), "\n";

exit(0);
