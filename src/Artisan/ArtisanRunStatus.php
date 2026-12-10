<?php

declare(strict_types=1);

namespace LaravelAwsOps\Artisan;

enum ArtisanRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case TimedOut = 'timed_out';

    public function isFinal(): bool
    {
        return ! in_array($this, [self::Queued, self::Running], true);
    }

    public function color(): string
    {
        return match ($this) {
            self::Queued, self::Running => 'info',
            self::Succeeded => 'success',
            self::Cancelled => 'gray',
            self::Failed, self::TimedOut => 'danger',
        };
    }
}
