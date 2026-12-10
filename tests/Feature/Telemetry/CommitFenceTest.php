<?php

declare(strict_types=1);

use LaravelAwsOps\Exceptions\CommitOutcomeUnknown;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use LaravelAwsOps\Telemetry\CommitFence;
use LaravelAwsOps\Telemetry\CommitFenceStream;
use NightOwl\Agent\DrainHeartbeat;

beforeEach(function (): void {
    /** Stamps each phase in turn on a real DrainHeartbeat. */
    $this->stamp = static function (DrainHeartbeat $heartbeat, string ...$phases): void {
        foreach ($phases as $phase) {
            $heartbeat->enter($phase);
        }
    };
});

it('registers its stream wrapper once', function (): void {
    CommitFenceStream::register();
    CommitFenceStream::register();

    $matches = array_filter(stream_get_wrappers(), static fn (string $w): bool => $w === 'ops-commit-fence');

    expect($matches)->toHaveCount(1);
});

it('proves the channel in heartbeat()', function (): void {
    $fence = CommitFence::create();

    expect($fence->heartbeat())->toBeInstanceOf(DrainHeartbeat::class)
        ->and($fence->lastPhase())->toBe('ops:fence-probe');
});

it('lets a normal write sequence through when armed', function (): void {
    $fence = CommitFence::create();
    $heartbeat = $fence->heartbeat();
    $fence->arm();

    ($this->stamp)($heartbeat, 'pg:connect', 'pg:begin', 'pg:write:request', 'pg:commit');

    expect($fence->commitSent())->toBeTrue()
        ->and($fence->lastPhase())->toBe('pg:commit');
});

it('stops any stamp after COMMIT in the same armed call', function (): void {
    $fence = CommitFence::create();
    $heartbeat = $fence->heartbeat();
    $fence->arm();

    ($this->stamp)($heartbeat, 'pg:connect', 'pg:begin', 'pg:write:request', 'pg:commit');

    $thrown = null;

    try {
        $heartbeat->enter('pg:connect');
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(CommitOutcomeUnknown::class)
        ->and($thrown)->toBeInstanceOf(PDOException::class)
        ->and($thrown->errorInfo[0])->toBe('08000')
        ->and($thrown->getCode())->toBe('08000');
});

it('never throws when disarmed', function (): void {
    $fence = CommitFence::create();
    $heartbeat = $fence->heartbeat();
    $fence->arm();

    ($this->stamp)($heartbeat, 'pg:connect', 'pg:begin', 'pg:write:request', 'pg:commit');
    $fence->disarm();
    $heartbeat->enter('pg:connect');

    expect($fence->lastPhase())->toBe('pg:connect');
});

it('resets commitSent on arm()', function (): void {
    $fence = CommitFence::create();
    $heartbeat = $fence->heartbeat();
    $fence->arm();
    ($this->stamp)($heartbeat, 'pg:begin', 'pg:commit');

    $fence->arm();
    ($this->stamp)($heartbeat, 'pg:begin', 'pg:connect');

    expect($fence->commitSent())->toBeFalse()
        ->and($fence->lastPhase())->toBe('pg:connect');
});

it('lets a pre-commit retry through', function (): void {
    $fence = CommitFence::create();
    $heartbeat = $fence->heartbeat();
    $fence->arm();

    ($this->stamp)($heartbeat, 'pg:begin', 'pg:copy:nightowl_requests_v2', 'pg:connect', 'pg:begin', 'pg:commit');

    expect($fence->commitSent())->toBeTrue();
});

it('ignores an unknown or collected fence id', function (): void {
    CommitFence::observe('nope', 'pg:commit');

    $fence = CommitFence::create();
    $id = $fence->id;
    $fence->arm();
    CommitFence::observe($id, 'pg:commit');

    unset($fence);
    gc_collect_cycles();

    // A collected fence is gone: a stamp after its COMMIT no longer throws.
    CommitFence::observe($id, 'pg:connect');

    // create() prunes the dead entry.
    CommitFence::create();
    $fences = (fn (): array => self::$fences)->bindTo(null, CommitFence::class)();

    expect($fences)->not->toHaveKey($id);
});

it('fails loudly in heartbeat() when the wrapper is gone', function (): void {
    $fence = CommitFence::create();
    stream_wrapper_unregister('ops-commit-fence');

    $thrown = null;

    try {
        // Without the wrapper, the stamp goes to an unknown scheme and is lost.
        $fence->heartbeat();
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        CommitFenceStream::register();
    }

    expect($thrown)->toBeInstanceOf(TelemetryWriteFailed::class)
        ->and($thrown->retryable)->toBeTrue()
        ->and($thrown->getMessage())->toContain('commit fence')
        ->and(in_array('ops-commit-fence', stream_get_wrappers(), true))->toBeTrue();
});
