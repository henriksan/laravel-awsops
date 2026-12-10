<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\Breakdown;

/** Scheduled tasks: runs, skipped and failed, with their schedule and durations. */
class ScheduledTasks extends BreakdownPage
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $title = 'Scheduled tasks';

    protected static ?string $slug = 'application/scheduled-tasks';

    protected static ?int $navigationSort = 6;

    public function breakdown(): Breakdown
    {
        return Breakdown::scheduledTasks();
    }
}
