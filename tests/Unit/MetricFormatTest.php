<?php

declare(strict_types=1);

use LaravelAwsOps\Metrics\MetricFormat;
use LaravelAwsOps\Metrics\MetricReading;
use LaravelAwsOps\Metrics\MetricSpec;

it('formats each unit', function (MetricFormat $format, float $value, string $expected): void {
    expect($format->format($value))->toBe($expected);
})->with([
    'number' => [MetricFormat::Number, 1234.56, '1,234.6'],
    'percent' => [MetricFormat::Percent, 91.0, '91 %'],
    'bytes' => [MetricFormat::Bytes, 1073741824.0, '1 GB'],
    'acu' => [MetricFormat::Acu, 2.5, '2.5 ACU'],
    'seconds' => [MetricFormat::Seconds, 0.01, '0.01 s'],
    'milliseconds' => [MetricFormat::Milliseconds, 15.0, '15 ms'],
]);

it('shows a dash for a missing value', function (): void {
    foreach (MetricFormat::cases() as $format) {
        expect($format->format(null))->toBe('—');
    }
});

it('warns only above the threshold', function (?float $warnAbove, ?float $latest, bool $warning): void {
    $reading = new MetricReading(new MetricSpec('cpu', 'CPU', 'AWS/RDS', 'CPUUtilization', [], warnAbove: $warnAbove), $latest, $latest, null);

    expect($reading->isWarning())->toBe($warning);
})->with([
    'at the threshold' => [80.0, 80.0, false],
    'above it' => [80.0, 80.1, true],
    'no reading' => [80.0, null, false],
    'no threshold' => [null, 99.0, false],
]);
