<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use LaravelAwsOps\Telemetry\BatchClaims;
use LaravelAwsOps\Telemetry\ClaimResult;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;

beforeEach(function (): void {
    config()->set('cache.stores.telemetry', ['driver' => 'array']);
    // A redis store on a Redis connection that is not configured.
    config()->set('cache.stores.broken', ['driver' => 'redis', 'connection' => 'missing']);
    config()->set('ops.telemetry.cache_store', 'telemetry');
});

it('counts per counter', function (): void {
    $counters = TelemetryCounters::fromConfig(app());

    $all = $counters->all();
    expect(array_keys($all))->toBe(array_map(static fn (TelemetryCounter $c): string => $c->value, TelemetryCounter::cases()));
    foreach ($all as $value) {
        expect($value)->toBe(0);
    }

    $counters->bump(TelemetryCounter::DroppedBackpressure);
    $counters->bump(TelemetryCounter::DroppedBackpressure);
    $counters->bump(TelemetryCounter::DroppedBackpressure, 0);

    expect($counters->all()['dropped_backpressure'])->toBe(2)
        ->and($counters->all()['sampled_out'])->toBe(0);
});

it('records writes', function (): void {
    Carbon::setTestNow('2026-12-03 12:00:00');
    $counters = TelemetryCounters::fromConfig(app());

    $counters->recordWrite(7);

    expect($counters->all()['written_batches'])->toBe(1)
        ->and($counters->all()['written_records'])->toBe(7)
        ->and($counters->lastWrite())->toBe(Carbon::now()->getTimestamp())
        ->and($counters->storeDriver())->toBe('array');

    Carbon::setTestNow();
});

it('never keeps an error message', function (): void {
    $counters = TelemetryCounters::fromConfig(app());

    $counters->recordError(new RuntimeException('password=pg-secret-123'));
    $error = $counters->lastError();

    expect($error)->not->toBeNull()
        ->and($error['class'])->toBe('RuntimeException')
        ->and(json_encode($error))->not->toContain('pg-secret-123');

    $counters->recordError(new TelemetryWriteFailed('failed', retryable: true, sqlstate: '55P03'));

    expect($counters->lastError()['sqlstate'])->toBe('55P03')
        ->and($counters->lastError()['class'])->toBe(TelemetryWriteFailed::class);
});

it('builds a write failure without the writer message', function (): void {
    $failed = TelemetryWriteFailed::fromWriter(new RuntimeException('COPY row: secret-value'), false, '23505', 'nightowl_requests');

    expect($failed->getMessage())->toContain('RuntimeException')->toContain('23505')->toContain('nightowl_requests')
        ->not->toContain('secret-value')
        ->and($failed->getPrevious())->toBeNull()
        ->and($failed->retryable)->toBeFalse()
        ->and(TelemetryWriteFailed::corrupt()->getMessage())->toBe('Telemetry batch could not be decoded')
        ->and(TelemetryWriteFailed::corrupt()->retryable)->toBeFalse()
        ->and(TelemetryWriteFailed::fenceUnavailable()->retryable)->toBeTrue()
        ->and(TelemetryWriteFailed::fenceUnavailable()->getMessage())->toContain('commit fence');
});

it('fails open when the counter store is down', function (): void {
    config()->set('ops.telemetry.cache_store', 'broken');
    $counters = TelemetryCounters::fromConfig(app());

    $counters->bump(TelemetryCounter::Failed);
    $counters->recordWrite(3);
    $counters->recordError(new RuntimeException('x'));

    foreach ($counters->all() as $value) {
        expect($value)->toBeNull();
    }

    expect($counters->lastWrite())->toBeNull()
        ->and($counters->lastError())->toBeNull();
});

it('claims a batch once', function (): void {
    $claims = BatchClaims::fromConfig(app());

    expect($claims->claim('a'))->toBe(ClaimResult::Claimed)
        ->and($claims->claim('a'))->toBe(ClaimResult::Interrupted);

    $claims->markWritten('a');
    expect($claims->claim('a'))->toBe(ClaimResult::Written);

    expect($claims->claim('b'))->toBe(ClaimResult::Claimed);
    $claims->markAmbiguous('b');
    expect($claims->claim('b'))->toBe(ClaimResult::Written);

    expect($claims->claim('c'))->toBe(ClaimResult::Claimed);
    $claims->release('c');
    expect($claims->claim('c'))->toBe(ClaimResult::Claimed);
});

it('expires claims after claim_ttl', function (): void {
    config()->set('ops.telemetry.claim_ttl', 60);
    $claims = BatchClaims::fromConfig(app());

    expect($claims->claim('a'))->toBe(ClaimResult::Claimed);

    $this->travel(61)->seconds();

    expect($claims->claim('a'))->toBe(ClaimResult::Claimed);
});

it('fails loudly when the claim store is down', function (): void {
    config()->set('ops.telemetry.cache_store', 'broken');

    $thrown = null;

    try {
        BatchClaims::fromConfig(app())->claim('a');
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(Throwable::class);
});
