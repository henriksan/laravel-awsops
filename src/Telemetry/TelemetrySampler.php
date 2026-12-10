<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Closure;

/**
 * The ops sampling layer (ops.telemetry.sampling.*), applied to a whole
 * batch at digest() by its root record. It runs after Nightwatch's own
 * sampling, which flushes an unsampled execution before it reaches here.
 */
final class TelemetrySampler
{
    /** Root record type => sampling key, in precedence order. */
    public const array Roots = [
        'request' => 'requests',
        'command' => 'commands',
        'job-attempt' => 'jobs',
        'scheduled-task' => 'scheduled_tasks',
    ];

    /** @var Closure(): float */
    private Closure $random;

    /**
     * @param  array<string, float>  $rates  sampling key => rate in [0, 1]
     * @param  (Closure(): float)|null  $random  a roll in [0, 1)
     */
    public function __construct(
        private readonly array $rates,
        ?Closure $random = null,
    ) {
        $this->random = $random ?? static fn (): float => random_int(0, PHP_INT_MAX - 1) / PHP_INT_MAX;
    }

    public static function fromConfig(TelemetryConfig $config): self
    {
        return new self($config->sampling);
    }

    /**
     * @param  array<int, array<mixed>>  $records
     */
    public function keep(array $records): bool
    {
        $kind = $this->kind($records);

        if ($kind === null) {
            return true;
        }

        $rate = $this->rate($kind);

        foreach ($records as $record) {
            if (($record['t'] ?? null) === 'exception') {
                $rate = max($rate, $this->rate('exceptions'));

                break;
            }
        }

        return $rate >= 1.0 || ($rate > 0.0 && $this->roll() < $rate);
    }

    /**
     * @param  array<int, array<mixed>>  $records
     */
    private function kind(array $records): ?string
    {
        $types = [];

        foreach ($records as $record) {
            $type = $record['t'] ?? null;

            if (is_string($type)) {
                $types[$type] = true;
            }
        }

        foreach (self::Roots as $type => $key) {
            if (isset($types[$type])) {
                return $key;
            }
        }

        return null;
    }

    private function rate(string $key): float
    {
        return $this->rates[$key] ?? 1.0;
    }

    private function roll(): float
    {
        return ($this->random)();
    }
}
