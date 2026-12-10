<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\CountingProbe;

it('merges safe defaults', function (): void {
    expect(config('ops.agent.enabled'))->toBeFalse()
        ->and(config('ops.console.enabled'))->toBeFalse()
        ->and(config('ops.console.path'))->toBe('ops')
        ->and(config('ops.console.domain'))->toBeNull();
});

it('reserves the sections later work fills', function (): void {
    expect(config('ops.agent.scopes'))->toBe([])
        ->and(config('ops.telemetry.enabled'))->toBeFalse()
        ->and(config('ops.telemetry.queue'))->toBe('ops-telemetry')
        ->and(config('ops.aws.apps'))->toBe([]);
});

it('reads the role switches from the environment', function (): void {
    foreach (['true' => true, '1' => true, 'false' => false, 'off' => false, 'garbage' => false] as $value => $expected) {
        $this->setOpsEnv('OPS_AGENT_ENABLED', (string) $value);
        expect($this->freshOpsConfig()['agent']['enabled'])->toBe($expected, "OPS_AGENT_ENABLED={$value}");
    }

    $this->setOpsEnv('OPS_CONSOLE_ENABLED', 'yes');
    expect($this->freshOpsConfig()['console']['enabled'])->toBeTrue();
});

it('treats empty console env values as defaults', function (): void {
    $this->setOpsEnv('OPS_CONSOLE_DOMAIN', '');
    expect($this->freshOpsConfig()['console']['domain'])->toBeNull();

    $this->setOpsEnv('OPS_CONSOLE_PATH', 'admin/ops');
    expect($this->freshOpsConfig()['console']['path'])->toBe('admin/ops');

    $this->setOpsEnv('OPS_CONSOLE_PATH', '');
    expect($this->freshOpsConfig()['console']['path'])->toBe('ops');
});

it('has no App\\ class in the config defaults', function (): void {
    expect(json_encode($this->freshOpsConfig()))->not->toContain('App\\\\');
});

it('publishes the config under ops-config', function (): void {
    $paths = ServiceProvider::pathsToPublish(OpsServiceProvider::class, 'ops-config');

    $resolved = [];
    foreach ($paths as $from => $to) {
        $resolved[realpath($from)] = $to;
    }

    expect($resolved)->toBe([
        realpath(dirname(__DIR__, 2).'/config/ops.php') => config_path('ops.php'),
    ]);
});

it('registers no ops or ops-agent routes', function (): void {
    expect(preg_grep('#^ops(-agent)?(/|$)#', $this->routeUris()))->toBe([]);
});

it('answers 404 on the reserved paths', function (): void {
    $this->get('/ops')->assertNotFound();
    $this->get('/ops/anything')->assertNotFound();
    $this->get('/ops-agent')->assertNotFound();
    $this->get('/ops-agent/v1/health')->assertNotFound();
    $this->post('/ops-agent/v1/health')->assertNotFound();
});

it('registers no agent middleware group', function (): void {
    expect(app('router')->hasMiddlewareGroup('ops-agent'))->toBeFalse();
});

it('schedules nothing', function (): void {
    expect(app(Schedule::class)->events())->toBe([]);
});

it('offers the telemetry commands with both roles off and telemetry off', function (): void {
    expect(Artisan::all())->toHaveKeys(['ops:telemetry:status', 'ops:telemetry:maintain'])
        ->and(app(Schedule::class)->events())->toBe([]);
});

it('loads no package migrations', function (): void {
    $database = $this->packagePath('database');
    $ours = static fn (array $paths): array => array_values(array_filter(
        $paths,
        static fn (string $path): bool => str_starts_with($path, $database),
    ));

    expect($ours($this->loadedMigrationPaths()))->toBe([]);

    // Positive control: with the agent on, the package's own migrations load
    // and the same comparison finds them, so the check above is not vacuous.
    $this->rebootWith(agent: true);

    expect($ours($this->loadedMigrationPaths()))->not->toBe([]);
});

it('registers no event listeners from the package', function (): void {
    $src = $this->packagePath('src');
    $ours = static fn (string $class): bool => str_starts_with(ltrim($class, '\\'), 'LaravelAwsOps\\')
        && ! str_starts_with(ltrim($class, '\\'), 'LaravelAwsOps\\Tests\\');

    $scan = static function () use ($src, $ours): array {
        $hits = [];

        foreach (app('events')->getRawListeners() as $event => $listeners) {
            if ($ours((string) $event)) {
                $hits[] = "event {$event}";
            }

            foreach ($listeners as $listener) {
                if ($listener instanceof Closure) {
                    $file = (new ReflectionFunction($listener))->getFileName();
                    $real = $file === false ? false : realpath($file);
                    if ($real !== false && str_starts_with($real, $src.DIRECTORY_SEPARATOR)) {
                        $hits[] = "closure in {$real} for {$event}";
                    }

                    continue;
                }

                $class = match (true) {
                    is_string($listener) => explode('@', $listener)[0],
                    is_array($listener) && isset($listener[0]) => is_object($listener[0]) ? $listener[0]::class : (string) $listener[0],
                    is_object($listener) => $listener::class,
                    default => '',
                };

                if ($ours($class)) {
                    $hits[] = "{$class} for {$event}";
                }
            }
        }

        return $hits;
    };

    expect($scan())->toBe([]);

    // Control: the detector sees a package listener when one is registered.
    Event::listen('ops.control', 'LaravelAwsOps\Control\Listener@handle');

    expect($scan())->toHaveCount(1);
});

it('publishes a config free of tool annotations', function (): void {
    $config = (string) file_get_contents($this->packagePath('config/ops.php'));
    $phpstan = (string) file_get_contents($this->packagePath('phpstan.neon.dist'));

    expect($config)->not->toContain('@phpstan')
        ->not->toContain('larastan')
        ->and($phpstan)->toContain('identifier: larastan.noEnvCallsOutsideOfConfig')
        ->toContain('path: config/ops.php')
        ->not->toContain('noEnvCallsOutsideOfConfig: false');
});

it('restores the environment it changed', function (): void {
    $original = [getenv('OPS_CONSOLE_PATH'), $_ENV['OPS_CONSOLE_PATH'] ?? null, $_SERVER['OPS_CONSOLE_PATH'] ?? null];

    $this->setOpsEnv('OPS_CONSOLE_PATH', 'changed/path');
    expect($this->freshOpsConfig()['console']['path'])->toBe('changed/path');

    $this->restoreOpsEnv();
    $this->restoreOpsEnv();

    expect([getenv('OPS_CONSOLE_PATH'), $_ENV['OPS_CONSOLE_PATH'] ?? null, $_SERVER['OPS_CONSOLE_PATH'] ?? null])
        ->toBe($original);
});

it('never probes console dependencies while off', function (): void {
    $filament = new CountingProbe(true);
    $awsSdk = new CountingProbe(true);
    Requirements::detectFilamentUsing(Closure::fromCallable($filament));
    Requirements::detectAwsSdkUsing(Closure::fromCallable($awsSdk));

    $this->rebootWith();

    expect($filament->calls)->toBe(0)
        ->and($awsSdk->calls)->toBe(0);
});

it('stays off for a string false in config', function (): void {
    config()->set('ops.agent.enabled', 'false');

    $this->app->getProvider(OpsServiceProvider::class)->boot();

    expect(app('router')->hasMiddlewareGroup('ops-agent'))->toBeFalse();
});
