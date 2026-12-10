<?php

declare(strict_types=1);

namespace LaravelAwsOps\Metrics;

use Illuminate\Support\Number;

enum MetricFormat: string
{
    case Number = 'number';
    case Percent = 'percent';
    case Bytes = 'bytes';
    case Acu = 'acu';
    case Seconds = 'seconds';
    case Milliseconds = 'ms';

    public function format(?float $value): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($this) {
            self::Number => self::number($value, 1),
            self::Percent => self::number($value, 1).' %',
            self::Bytes => Number::fileSize($value, maxPrecision: 1),
            self::Acu => self::number($value, 1).' ACU',
            self::Seconds => self::number($value, 2).' s',
            self::Milliseconds => self::number($value, 1).' ms',
        };
    }

    /**
     * Number::format answers false when intl cannot format the value; fall
     * back to plain digits then, never to an empty cell.
     */
    private static function number(float $value, int $maxPrecision): string
    {
        $formatted = Number::format($value, maxPrecision: $maxPrecision);

        if ($formatted !== false) {
            return $formatted;
        }

        $plain = number_format($value, $maxPrecision);

        return str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;
    }
}
