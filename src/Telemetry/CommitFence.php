<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use LaravelAwsOps\Exceptions\CommitOutcomeUnknown;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use NightOwl\Agent\DrainHeartbeat;
use WeakReference;

/**
 * Stops the NightOwl writer's own reconnect-and-retry from re-sending a batch
 * whose COMMIT was already sent.
 *
 * RecordWriter (fork v2.4.8) accepts a public DrainHeartbeat and stamps a
 * phase on it before every blocking call: "pg:commit" immediately before
 * $pdo->commit(), and "pg:connect" at the top of connect(), which every
 * reconnect passes through. DrainHeartbeat throttles only repeats of the
 * same phase (1 s); a phase change always stamps. So after "pg:commit" the
 * next stamp of a re-run ("pg:connect") always arrives.
 *
 * The heartbeat's path points at this package's stream wrapper
 * (ops-commit-fence://<id>), so each stamp reaches observe(). While armed for
 * one write() call, any stamp after "pg:commit" means the fork is running the
 * batch again: observe() throws CommitOutcomeUnknown, before a row is sent.
 *
 * DrainHeartbeat writes with @file_put_contents(); the @ silences warnings
 * only, and an exception thrown from a user stream wrapper propagates through
 * it (verified on PHP 8.5). The wrapper is a local userland wrapper (no
 * STREAM_IS_URL), so it works with allow_url_fopen=0, and it never touches
 * the filesystem.
 */
final class CommitFence
{
    public const string Protocol = 'ops-commit-fence';

    public const string CommitPhase = 'pg:commit';

    public const string ProbePhase = 'ops:fence-probe';

    /** @var array<string, WeakReference<self>> */
    private static array $fences = [];

    private bool $armed = false;

    private bool $commitSent = false;

    private ?string $lastPhase = null;

    private function __construct(public readonly string $id) {}

    public static function create(): self
    {
        CommitFenceStream::register();

        foreach (self::$fences as $id => $ref) {
            if ($ref->get() === null) {
                unset(self::$fences[$id]);
            }
        }

        $fence = new self(bin2hex(random_bytes(16)));
        self::$fences[$fence->id] = WeakReference::create($fence);

        return $fence;
    }

    /**
     * A heartbeat wired to this fence; the channel is proven live first.
     *
     * @throws TelemetryWriteFailed when the stamps do not arrive
     */
    public function heartbeat(): DrainHeartbeat
    {
        $heartbeat = new DrainHeartbeat(self::Protocol.'://'.$this->id);
        $heartbeat->enter(self::ProbePhase);

        if ($this->lastPhase !== self::ProbePhase) {
            throw TelemetryWriteFailed::fenceUnavailable();
        }

        return $heartbeat;
    }

    public function arm(): void
    {
        $this->armed = true;
        $this->commitSent = false;
    }

    public function disarm(): void
    {
        $this->armed = false;
    }

    public function commitSent(): bool
    {
        return $this->commitSent;
    }

    public function lastPhase(): ?string
    {
        return $this->lastPhase;
    }

    /**
     * @internal called by CommitFenceStream for every heartbeat stamp
     *
     * @throws CommitOutcomeUnknown on any stamp after COMMIT in an armed call
     */
    public static function observe(string $id, string $phase): void
    {
        $fence = (self::$fences[$id] ?? null)?->get();

        if ($fence === null) {
            return;
        }

        $fence->lastPhase = $phase;

        if (! $fence->armed) {
            return;
        }

        if ($fence->commitSent) {
            throw CommitOutcomeUnknown::rerunAfterCommit();
        }

        if ($phase === self::CommitPhase) {
            $fence->commitSent = true;
        }
    }
}
