<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

/**
 * What one live poll found: the new lines oldest first, a notice per source
 * that could not be read (or was cut short), and the cursor for the next
 * poll.
 */
final readonly class LiveTailBatch
{
    /**
     * @param  list<LiveLogLine>  $lines
     * @param  array<string, string>  $notices  source key => message
     */
    public function __construct(
        public array $lines,
        public array $notices,
        public LiveTailCursor $cursor,
    ) {}
}
