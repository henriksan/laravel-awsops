<?php

declare(strict_types=1);

use LaravelAwsOps\Logs\TimeRange;

it('maps each range to its minutes and label', function (string $value, int $minutes, string $label): void {
    $range = TimeRange::from($value);

    expect($range->minutes())->toBe($minutes)
        ->and($range->label())->toBe($label)
        ->and(TimeRange::tryFrom('7d'))->toBeNull();
})->with([
    ['15m', 15, 'Last 15 minutes'],
    ['1h', 60, 'Last hour'],
    ['6h', 360, 'Last 6 hours'],
    ['24h', 1440, 'Last 24 hours'],
]);
