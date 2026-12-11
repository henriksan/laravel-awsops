<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Tests\Support\AgentSigner;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/** @return list<RouteDefinition> */
$agentRoutes = static fn (): array => array_values(array_filter(
    Route::getRoutes()->getRoutes(),
    static fn (RouteDefinition $route): bool => str_starts_with($route->uri(), 'ops-agent/'),
));

it('binds to the configured host', function () use ($agentRoutes): void {
    $this->bootAgent(config: ['ops.agent.host' => ' Agent.Example.Test ']);

    expect($agentRoutes())->not->toBe([]);

    foreach ($agentRoutes() as $route) {
        expect($route->getDomain())->toBe('agent.example.test');
    }

    $this->agentGet('http://localhost/ops-agent/v1/health')->assertNotFound();
    $this->agentGet('http://agent.example.test/ops-agent/v1/health')->assertOk();
});

it('answers on any host without a binding', function () use ($agentRoutes): void {
    $this->bootAgent();

    foreach ($agentRoutes() as $route) {
        expect($route->getDomain())->toBeNull();
    }
});

it('restricts to the IP allow-list', function (): void {
    $this->bootAgent(config: ['ops.agent.allowed_ips' => ['10.0.0.0/8']]);

    $this->getJson('/ops-agent/v1/health')->assertNotFound();
    $this->agentGet('v1/health', server: ['REMOTE_ADDR' => '10.1.2.3'])->assertOk();

    $this->bootAgent(config: ['ops.agent.allowed_ips' => ['not-an-ip']]);

    $this->getJson('/ops-agent/v1/health')->assertNotFound();
    $this->agentGet('v1/health')->assertNotFound();
    $this->agentGet('v1/health', server: ['REMOTE_ADDR' => '10.1.2.3'])->assertNotFound();
});

it('refuses an IP outside the allow-list with a bare 404, without a trace even in debug mode', function (): void {
    $this->bootAgent(config: ['ops.agent.allowed_ips' => ['10.0.0.0/8'], 'app.debug' => true]);

    $body = (string) $this->agentGet('v1/health')->assertNotFound()->baseResponse->getContent();

    expect($body)->toBe('Not Found')
        ->and($body)->not->toContain(dirname(__DIR__, 3));
});

it('rate-limits per client IP', function (): void {
    $this->bootAgent(config: ['ops.agent.rate_limit' => 2, 'app.debug' => true]);

    $this->getJson('/ops-agent/v1/health')->assertStatus(401);
    $this->agentGet('v1/health')->assertOk();
    $refused = $this->agentGet('v1/health')->assertStatus(429)->assertHeader('Retry-After');

    // Answered by the limiter, not thrown: no debug page with the app's paths.
    expect((string) $refused->baseResponse->getContent())->toBe('Too Many Requests');

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->getJson('/ops-agent/v1/health')->assertStatus(401);
});

it('falls back to 300 for an invalid rate limit', function (mixed $limit): void {
    $this->bootAgent(config: ['ops.agent.rate_limit' => $limit]);

    $resolved = RateLimiter::limiter('ops-agent')(Request::create('/ops-agent/v1/health'));

    expect($resolved)->toBeInstanceOf(Limit::class)
        ->and($resolved->maxAttempts)->toBe(300);
})->with([0, 'x']);

it('reads its env with empty meaning none', function (): void {
    foreach (['OPS_AGENT_HOST', 'OPS_AGENT_CACHE_STORE', 'OPS_DEPLOY_COMMIT'] as $name) {
        $this->setOpsEnv($name, '');
    }

    $agent = $this->freshOpsConfig()['agent'];

    expect($agent['host'])->toBeNull()
        ->and($agent['cache_store'])->toBeNull()
        ->and($agent['deploy_commit'])->toBeNull();

    $this->setOpsEnv('OPS_AGENT_HOST', 'agent.example.test');
    $this->setOpsEnv('OPS_AGENT_CACHE_STORE', 'redis');
    $this->setOpsEnv('OPS_DEPLOY_COMMIT', 'abc1234');

    $agent = $this->freshOpsConfig()['agent'];

    expect($agent['host'])->toBe('agent.example.test')
        ->and($agent['cache_store'])->toBe('redis')
        ->and($agent['deploy_commit'])->toBe('abc1234')
        ->and(config('ops.agent.scopes'))->toBe([]);
});

it('keeps the nonce in the configured store', function (): void {
    $this->bootAgent(config: ['ops.agent.cache_store' => 'file']);
    Cache::store('file')->flush();

    $url = $this->agentUrl('v1/health');
    $nonce = bin2hex(random_bytes(16));
    $headers = AgentSigner::headers($this->consoleKey, 'GET', $url, override: ['nonce' => $nonce]);

    $this->agentSend('GET', $url, $headers)->assertOk();
    $this->agentSend('GET', $url, $headers)->assertStatus(401);

    $cacheKey = 'ops-agent:nonce:'.hash('sha256', $this->consoleKey->keyId().'|'.$nonce);

    expect(Cache::store('file')->has($cacheKey))->toBeTrue()
        ->and(Cache::store('array')->has($cacheKey))->toBeFalse()
        ->and(HttpMessageSignature::NonceSeconds)->toBe(300);

    Cache::store('file')->flush();
});
