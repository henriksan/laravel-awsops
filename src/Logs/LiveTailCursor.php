<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

/**
 * Where a live tail is: the newest event time seen, and the ids of the
 * events seen within LiveTail::LagMillis of it (each poll reads that window
 * again for late events, and drops the ones it already returned).
 */
final readonly class LiveTailCursor
{
    /**
     * @param  array<string, int>  $seen  line id => event time (ms)
     */
    public function __construct(
        public ?int $sinceMs = null,
        public array $seen = [],
    ) {}

    /**
     * @param  array<string, mixed>|null  $state  toArray(), from the cache
     */
    public static function fromArray(?array $state): self
    {
        if ($state === null) {
            return new self;
        }

        $since = $state['since'] ?? null;
        $seen = $state['seen'] ?? [];

        return new self(is_int($since) ? $since : null, is_array($seen) ? array_map(intval(...), $seen) : []);
    }

    /**
     * @return array{since: ?int, seen: array<string, int>}
     */
    public function toArray(): array
    {
        return ['since' => $this->sinceMs, 'seen' => $this->seen];
    }
}
