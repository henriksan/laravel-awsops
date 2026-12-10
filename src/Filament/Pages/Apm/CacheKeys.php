<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\Breakdown;

/** Cache use by key pattern and store: hits, misses, writes and failures. */
class CacheKeys extends BreakdownPage
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-bolt';

    protected static ?string $title = 'Cache';

    protected static ?string $slug = 'application/cache';

    protected static ?int $navigationSort = 8;

    public function breakdown(): Breakdown
    {
        return Breakdown::cache();
    }
}
