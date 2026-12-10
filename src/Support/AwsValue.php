<?php

declare(strict_types=1);

namespace LaravelAwsOps\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Small helpers for values in AWS SDK results.
 */
final class AwsValue
{
    public static function time(mixed $value): ?CarbonImmutable
    {
        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value),
            is_int($value), is_float($value) => CarbonImmutable::createFromTimestamp($value),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value),
            default => null,
        };
    }

    /**
     * "arn:aws:ecs:…:task-definition/web:123" → "web:123".
     */
    public static function arnName(?string $arn): ?string
    {
        if ($arn === null || $arn === '') {
            return null;
        }

        $slash = strrpos($arn, '/');

        return $slash === false ? $arn : substr($arn, $slash + 1);
    }
}
