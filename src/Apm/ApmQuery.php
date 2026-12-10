<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

/**
 * What one APM read asks of an app: one of its environments over one
 * range, and optionally at most $limit rows. The app checks every value
 * against its own config (Agent\AppApm), so nothing here is trusted.
 */
final readonly class ApmQuery
{
    public function __construct(
        public string $environment,
        public ApmRange $range,
        public ?int $limit = null,
    ) {}

    public static function of(ApmScope $scope, ?int $limit = null): self
    {
        return new self($scope->environment, $scope->range, $limit);
    }

    /**
     * The read's parameters as the agent takes them in its query string.
     *
     * @return array<string, string>
     */
    public function parameters(): array
    {
        $parameters = ['environment' => $this->environment, 'range' => $this->range->value];

        if ($this->limit !== null) {
            $parameters['limit'] = (string) $this->limit;
        }

        return $parameters;
    }
}
