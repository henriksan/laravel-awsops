<?php

declare(strict_types=1);

namespace LaravelAwsOps\Metrics;

use Carbon\CarbonImmutable;

final readonly class MetricReading
{
    public function __construct(
        public MetricSpec $spec,
        public ?float $latest,
        public ?float $max,
        public ?CarbonImmutable $at,
    ) {}

    public function isWarning(): bool
    {
        return $this->spec->warnAbove !== null && $this->latest !== null && $this->latest > $this->spec->warnAbove;
    }

    public function latestFormatted(): string
    {
        return $this->spec->format->format($this->latest);
    }

    public function maxFormatted(): string
    {
        return $this->spec->format->format($this->max);
    }
}
