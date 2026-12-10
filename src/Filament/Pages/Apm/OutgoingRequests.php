<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use LaravelAwsOps\Apm\Breakdown;

/** HTTP calls the app makes, by host: status classes and durations. */
class OutgoingRequests extends BreakdownPage
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-arrow-up-right';

    protected static ?string $title = 'Outgoing requests';

    protected static ?string $slug = 'application/outgoing';

    protected static ?int $navigationSort = 9;

    public function breakdown(): Breakdown
    {
        return Breakdown::outgoing();
    }
}
