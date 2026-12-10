<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

/**
 * One scaling policy of a service's scalable target, as
 * DescribeScalingPolicies returned it. $configuration is its
 * TargetTrackingScalingConfiguration untouched, so a change of the target
 * value writes every other field back exactly as read.
 */
final readonly class ScalingPolicy
{
    public const string TargetTracking = 'TargetTrackingScaling';

    /**
     * @param  array<string, mixed>  $configuration
     */
    public function __construct(
        public string $name,
        public string $type,
        public array $configuration,
    ) {}

    /**
     * @param  array<string, mixed>  $policy  a DescribeScalingPolicies entry
     */
    public static function fromAws(array $policy): self
    {
        $configuration = $policy['TargetTrackingScalingConfiguration'] ?? [];

        return new self(
            name: (string) ($policy['PolicyName'] ?? ''),
            type: (string) ($policy['PolicyType'] ?? ''),
            configuration: is_array($configuration) ? $configuration : [],
        );
    }

    public function isTargetTracking(): bool
    {
        return $this->type === self::TargetTracking && $this->configuration !== [];
    }

    /** ECSServiceAverageCPUUtilization, ALBRequestCountPerTarget…, or "custom". */
    public function metricType(): ?string
    {
        if (isset($this->configuration['PredefinedMetricSpecification']['PredefinedMetricType'])) {
            return (string) $this->configuration['PredefinedMetricSpecification']['PredefinedMetricType'];
        }

        return isset($this->configuration['CustomizedMetricSpecification']) ? 'custom' : null;
    }

    public function targetValue(): ?float
    {
        $value = $this->configuration['TargetValue'] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    public function scaleOutCooldown(): ?int
    {
        $value = $this->configuration['ScaleOutCooldown'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    public function scaleInCooldown(): ?int
    {
        $value = $this->configuration['ScaleInCooldown'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    public function disablesScaleIn(): bool
    {
        return (bool) ($this->configuration['DisableScaleIn'] ?? false);
    }
}
