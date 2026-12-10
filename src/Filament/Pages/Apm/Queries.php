<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\Breakdown;

/** Database queries by SQL shape, costliest total time first. */
class Queries extends BreakdownPage
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $title = 'Queries';

    protected static ?string $slug = 'application/queries';

    protected static ?int $navigationSort = 7;

    public function breakdown(): Breakdown
    {
        return Breakdown::queries();
    }
}
