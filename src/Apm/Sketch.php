<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

/**
 * Percentiles from NightOwl's duration sketches. A query merges a group's
 * rows with nightowl_ddsketch_agg(sketch) and reads min(min_duration) and
 * max(max_duration) beside it; NightOwl's own DDSketchHistogram then gives
 * the percentile (1 % relative error, clamped to the exact min and max).
 * The histogram is optional: without NightOwl's agent installed, every
 * percentile is null and the pages show "—". Durations are stored in
 * microseconds; these return milliseconds.
 */
final class Sketch
{
    // A string: nothing autoloads it and the package does not require NightOwl.
    public const string HistogramClass = 'NightOwl\\Support\\DDSketchHistogram';

    /**
     * @param  mixed  $sketch  the merged bytea as PDO returns it (stream or string)
     */
    public static function percentileMs(mixed $sketch, float $percentile, mixed $minUs = null, mixed $maxUs = null): ?float
    {
        if (! class_exists(self::HistogramClass)) {
            return null;
        }

        $histogram = self::HistogramClass;
        $counts = $histogram::countsFromDb($sketch);

        if ($counts === null) {
            return null;
        }

        $us = $histogram::percentile(
            $counts,
            $percentile,
            $minUs === null ? null : (int) $minUs,
            $maxUs === null ? null : (int) $maxUs,
        );

        return round(((float) $us) / 1_000, 2);
    }

    /** A total or average in microseconds as milliseconds. */
    public static function ms(mixed $us): ?float
    {
        return $us === null ? null : round(((float) $us) / 1_000, 2);
    }
}
