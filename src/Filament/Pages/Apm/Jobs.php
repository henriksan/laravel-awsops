<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\Breakdown;

/** Queued jobs by class: processed, released and failed attempts with their durations. */
class Jobs extends BreakdownPage
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-briefcase';

    protected static ?string $title = 'Jobs';

    protected static ?string $slug = 'application/jobs';

    protected static ?int $navigationSort = 4;

    public function breakdown(): Breakdown
    {
        return Breakdown::jobs();
    }
}
