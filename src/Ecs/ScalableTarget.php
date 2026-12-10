<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

/**
 * A service's application-autoscaling target (its desired count between
 * min and max) and its policies.
 */
final readonly class ScalableTarget
{
    public const string Namespace = 'ecs';

    public const string Dimension = 'ecs:service:DesiredCount';

    /** The bounds the panel accepts for min and max. */
    public const int LowestMin = 1;

    public const int HighestMax = 20;

    /**
     * @param  list<ScalingPolicy>  $policies
     */
    public function __construct(
        public string $resourceId,
        public int $min,
        public int $max,
        public array $policies,
    ) {}

    public static function resourceId(string $cluster, string $serviceName): string
    {
        return 'service/'.$cluster.'/'.$serviceName;
    }

    public function policy(string $name): ?ScalingPolicy
    {
        foreach ($this->policies as $policy) {
            if ($policy->name === $name) {
                return $policy;
            }
        }

        return null;
    }
}
