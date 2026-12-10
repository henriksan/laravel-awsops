<?php

declare(strict_types=1);

namespace LaravelAwsOps\Metrics;

final readonly class MetricSpec
{
    /**
     * @param  string  $id  lower-case letters, digits and _ (GetMetricData Id)
     * @param  array<string, string>  $dimensions
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $namespace,
        public string $metricName,
        public array $dimensions,
        public string $stat = 'Average',
        public MetricFormat $format = MetricFormat::Number,
        public ?float $warnAbove = null,
    ) {}
}
