<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Connections\CircuitBreaker;

beforeEach(function (): void {
    config()->set('cache.default', 'array');
    config()->set('ops.fleet', [
        'timeout' => 2,
        'read_retries' => 1,
        'breaker' => ['failures' => 3, 'cooldown_seconds' => 30],
        'cache_store' => null,
    ]);
    Cache::store('array')->flush();
    $this->breaker = app(CircuitBreaker::class);
});

$fail = static function (CircuitBreaker $breaker, string $key, int $times): void {
    for ($i = 0; $i < $times; $i++) {
        $breaker->recordFailure($key);
    }
};

it('is closed by default', function (): void {
    expect($this->breaker->allows('portal'))->toBeTrue()
        ->and($this->breaker->retryIn('portal'))->toBeNull();
});

it('stays closed below the threshold', function () use ($fail): void {
    $fail($this->breaker, 'portal', 2);

    expect($this->breaker->allows('portal'))->toBeTrue()
        ->and($this->breaker->retryIn('portal'))->toBeNull();
});

it('opens at three failures', function () use ($fail): void {
    $fail($this->breaker, 'portal', 3);

    expect($this->breaker->allows('portal'))->toBeFalse()
        ->and($this->breaker->retryIn('portal'))->toBeGreaterThanOrEqual(29)->toBeLessThanOrEqual(30);
});

it('is half-open after the cool-off and lets exactly one probe through', function () use ($fail): void {
    $fail($this->breaker, 'portal', 3);
    $this->travel(30)->seconds();

    expect($this->breaker->allows('portal'))->toBeTrue()
        ->and($this->breaker->allows('portal'))->toBeFalse()
        ->and(app(CircuitBreaker::class)->allows('portal'))->toBeFalse();
});

it('closes and resets on a probe success', function () use ($fail): void {
    $fail($this->breaker, 'portal', 3);
    $this->travel(30)->seconds();
    expect($this->breaker->allows('portal'))->toBeTrue();

    $this->breaker->recordSuccess('portal');

    expect($this->breaker->allows('portal'))->toBeTrue()
        ->and($this->breaker->retryIn('portal'))->toBeNull();

    $fail($this->breaker, 'portal', 2);

    expect($this->breaker->allows('portal'))->toBeTrue();
});

it('re-opens for another full cool-off on a probe failure', function () use ($fail): void {
    $fail($this->breaker, 'portal', 3);
    $this->travel(30)->seconds();
    expect($this->breaker->allows('portal'))->toBeTrue();

    $this->breaker->recordFailure('portal');

    expect($this->breaker->allows('portal'))->toBeFalse()
        ->and($this->breaker->retryIn('portal'))->toBeGreaterThanOrEqual(29)->toBeLessThanOrEqual(30);

    $this->travel(29)->seconds();
    expect($this->breaker->allows('portal'))->toBeFalse();

    $this->travel(1)->seconds();
    expect($this->breaker->allows('portal'))->toBeTrue()
        ->and($this->breaker->allows('portal'))->toBeFalse();
});

it('keeps one breaker per app', function () use ($fail): void {
    $fail($this->breaker, 'portal', 3);

    expect($this->breaker->allows('portal'))->toBeFalse()
        ->and($this->breaker->allows('rho'))->toBeTrue()
        ->and($this->breaker->retryIn('rho'))->toBeNull();
});

it('fails open when the cache store throws', function (): void {
    Cache::extend('ops-throwing', static fn ($app) => Cache::repository(new class implements Store
    {
        public function get($key): mixed
        {
            throw new RuntimeException('cache down');
        }

        public function many(array $keys): array
        {
            throw new RuntimeException('cache down');
        }

        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function putMany(array $values, $seconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function increment($key, $value = 1): int|bool
        {
            throw new RuntimeException('cache down');
        }

        public function decrement($key, $value = 1): int|bool
        {
            throw new RuntimeException('cache down');
        }

        public function forever($key, $value): bool
        {
            throw new RuntimeException('cache down');
        }

        public function forget($key): bool
        {
            throw new RuntimeException('cache down');
        }

        public function flush(): bool
        {
            throw new RuntimeException('cache down');
        }

        public function touch($key, $seconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function getPrefix(): string
        {
            return '';
        }
    }));
    config()->set('cache.stores.ops-broken', ['driver' => 'ops-throwing']);
    config()->set('ops.fleet.cache_store', 'ops-broken');

    $breaker = app(CircuitBreaker::class);

    for ($i = 0; $i < 5; $i++) {
        $breaker->recordFailure('portal');
    }
    $breaker->recordSuccess('portal');

    expect($breaker->allows('portal'))->toBeTrue()
        ->and($breaker->retryIn('portal'))->toBeNull();
});

it('fails open when the named store does not exist', function (): void {
    config()->set('ops.fleet.cache_store', 'no-such-store');

    $breaker = app(CircuitBreaker::class);
    $breaker->recordFailure('portal');

    expect($breaker->allows('portal'))->toBeTrue();
});

it('clamps its config', function (): void {
    config()->set('ops.fleet.breaker.failures', 0);
    config()->set('ops.fleet.breaker.cooldown_seconds', 'x');
    config()->set('ops.fleet.timeout', 500);
    config()->set('ops.fleet.read_retries', -1);

    expect(CircuitBreaker::failures())->toBe(1)
        ->and(CircuitBreaker::cooldown())->toBe(30)
        ->and(CircuitBreaker::timeout())->toBe(30.0)
        ->and(CircuitBreaker::readRetries())->toBe(0);

    config()->set('ops.fleet.timeout', 0.01);
    expect(CircuitBreaker::timeout())->toBe(0.1);

    config()->set('ops.fleet', []);
    expect(CircuitBreaker::failures())->toBe(3)
        ->and(CircuitBreaker::cooldown())->toBe(30)
        ->and(CircuitBreaker::timeout())->toBe(2.0)
        ->and(CircuitBreaker::readRetries())->toBe(1);
});

it('opens after one failure when failures is clamped to 1', function (): void {
    config()->set('ops.fleet.breaker.failures', 0);

    $this->breaker->recordFailure('portal');

    expect($this->breaker->allows('portal'))->toBeFalse();
});
