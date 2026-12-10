<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\Breakdown;

/** Artisan commands: runs, failures and durations. */
class Commands extends BreakdownPage
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-command-line';

    protected static ?string $title = 'Commands';

    protected static ?string $slug = 'application/commands';

    protected static ?int $navigationSort = 5;

    public function breakdown(): Breakdown
    {
        return Breakdown::commands();
    }
}
