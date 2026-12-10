<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Agent\Http\Middleware\RequirePairedKey;
use LaravelAwsOps\Agent\Http\Middleware\RequireScope;
use LaravelAwsOps\Agent\Http\Middleware\RestrictAgentNetwork;
use LaravelAwsOps\Agent\Http\Middleware\VerifyAgentSignature;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\CountingProbe;

beforeEach(function (): void {
    $this->rebootWith(agent: true);
});

it('registers the agent route group', function (): void {
    $router = app('router');

    expect($router->hasMiddlewareGroup('ops-agent'))->toBeTrue()
        ->and($router->getMiddlewareGroups()['ops-agent'])->toBe(OpsServiceProvider::agentMiddleware());
});

it('puts every agent route in a signed group, each with a scope or a named key-management exception', function (): void {
    $routes = array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        static fn (RouteDefinition $route): bool => str_starts_with($route->uri(), 'ops-agent/'),
    ));

    expect($routes)->not->toBe([]);

    $exceptions = [];

    foreach ($routes as $route) {
        $middleware = $route->gatherMiddleware();
        $name = (string) $route->getName();
        $scoped = array_filter($middleware, static fn (mixed $m): bool => is_string($m) && str_starts_with($m, RequireScope::class));

        if ($name === 'ops.agent.v1.pair') {
            $exceptions[] = $name;

            expect(in_array('ops-agent-pairing', $middleware, true))->toBeTrue($route->uri())
                ->and(in_array('ops-agent', $middleware, true))->toBeFalse($route->uri())
                ->and($scoped)->toBe([], "{$route->uri()} names a scope");

            continue;
        }

        if (str_starts_with($name, 'ops.agent.v1.pairing.')) {
            $exceptions[] = $name;

            expect(in_array('ops-agent', $middleware, true))->toBeTrue($route->uri())
                ->and(in_array(RequirePairedKey::class, $middleware, true))->toBeTrue($route->uri())
                ->and($scoped)->toBe([], "{$route->uri()} names a scope");

            continue;
        }

        expect(in_array('ops-agent', $middleware, true))->toBeTrue($route->uri())
            ->and(array_filter($scoped, static fn (string $m): bool => str_starts_with($m, RequireScope::class.':')))
            ->not->toBe([], "{$route->uri()} names no scope");
    }

    sort($exceptions);

    expect($exceptions)->toBe([
        'ops.agent.v1.pair',
        'ops.agent.v1.pairing.retire',
        'ops.agent.v1.pairing.rotate',
        'ops.agent.v1.pairing.unpair',
    ]);

    $this->migrateSettingsTable();
    app(AppKeys::class)->create();

    $this->getJson('/ops-agent/v1/health')->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
});

it('registers the pairing middleware group', function (): void {
    $group = app('router')->getMiddlewareGroups()['ops-agent-pairing'];

    expect($group)->toBe(OpsServiceProvider::agentPairingMiddleware())
        ->and($group)->toContain(VerifyAgentSignature::class.':pairing')
        ->and($group[0])->toBe(RestrictAgentNetwork::class)
        ->and(array_filter($group, static fn (string $m): bool => str_starts_with($m, RequireScope::class)))->toBe([]);
});

it('answers 401 to an unsigned pair request', function (): void {
    $this->migrateSettingsTable();
    app(AppKeys::class)->create();

    $response = $this->postJson('/ops-agent/v1/pair', ['code' => 'x']);

    $response->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
    expect($response->headers->has('Signature'))->toBeFalse()
        ->and($response->headers->has('Signature-Input'))->toBeFalse();
});

it('registers the rate limiter only with the agent on', function (): void {
    expect(RateLimiter::limiter('ops-agent'))->toBeInstanceOf(Closure::class);

    $this->rebootWith();

    expect(RateLimiter::limiter('ops-agent'))->toBeNull();
});

it('does not turn the console on', function (): void {
    expect(config('ops.console.enabled'))->toBeFalse()
        ->and(preg_grep('#^ops(/|$)#', $this->routeUris()))->toBe([]);

    $this->get('/ops')->assertNotFound();
});

it('boots without Filament or the AWS SDK', function (): void {
    $this->pretendConsoleDependencies(filament: false, awsSdk: false);

    $this->rebootWith(agent: true);

    expect($this->app->isBooted())->toBeTrue()
        ->and(app('router')->hasMiddlewareGroup('ops-agent'))->toBeTrue()
        ->and(Requirements::filamentInstalled())->toBeFalse()
        ->and(Requirements::awsSdkInstalled())->toBeFalse()
        ->and(Requirements::missingForConsole())->toBe(['filament/filament' => '^5', 'aws/aws-sdk-php' => '^3']);

    // Real detection follows what Composer installed.
    Requirements::detectFilamentUsing(null);

    expect(Requirements::filamentInstalled())->toBe(InstalledVersions::isInstalled('filament/filament'));
});

it('never checks console dependencies', function (): void {
    $filament = new CountingProbe(false);
    $awsSdk = new CountingProbe(false);
    Requirements::detectFilamentUsing(Closure::fromCallable($filament));
    Requirements::detectAwsSdkUsing(Closure::fromCallable($awsSdk));

    $this->rebootWith(agent: true);

    expect($this->app->isBooted())->toBeTrue()
        ->and($filament->calls)->toBe(0)
        ->and($awsSdk->calls)->toBe(0);
});

it('schedules nothing', function (): void {
    expect(app(Schedule::class)->events())->toBe([]);
});
