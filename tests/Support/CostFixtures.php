<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use LaravelAwsOps\Costs\CostExplorer;
use Throwable;

/**
 * Cost Explorer replies for 2026-11-10 12:00 UTC: day 10 of a 30-day month,
 * so a service's linear estimate is its month to date × 3.
 */
final class CostFixtures
{
    /** @var array<string, string> */
    public const array NovemberToDate = [
        'Amazon Elastic Container Service' => '10.123456',
        'Amazon Relational Database Service' => '20.5',
        'AWS Key Management Service' => '0.001',
        'Tax' => '0.0001',
    ];

    /** @var array<string, string> */
    public const array October = [
        'Amazon Elastic Container Service' => '25.00',
        'Amazon Relational Database Service' => '70.10',
        'AWS Key Management Service' => '0.002',
        'AmazonCloudWatch' => '3.333',
    ];

    /**
     * @param  array<string, string>  $services
     * @return array<string, mixed>
     */
    public static function groups(string $start, string $end, array $services): array
    {
        return ['ResultsByTime' => [[
            'TimePeriod' => ['Start' => $start, 'End' => $end],
            'Total' => [],
            'Groups' => array_map(fn (string $service, string $amount): array => [
                'Keys' => [$service],
                'Metrics' => ['UnblendedCost' => ['Amount' => $amount, 'Unit' => 'USD']],
            ], array_keys($services), array_values($services)),
            'Estimated' => true,
        ]]];
    }

    /**
     * The routes of MonthlyCosts' four Cost Explorer queries (TestCase::routeAws).
     *
     * @param  array<string, mixed>|Throwable  $forecast
     * @param  (Closure(array<string, mixed>): void)|null  $inspect  runs on every request's arguments
     * @return array<string, mixed>
     */
    public static function routes(array|Throwable $forecast = ['Total' => ['Amount' => '60.00', 'Unit' => 'USD']], ?Throwable $costAndUsage = null, ?Closure $inspect = null): array
    {
        $inspect ??= function (array $args): void {};

        return [
            'GetCostAndUsage' => function (array $args) use ($costAndUsage, $inspect): array|Throwable {
                $inspect($args);

                if ($costAndUsage !== null) {
                    return $costAndUsage;
                }

                expect($args['Metrics'])->toBe([CostExplorer::Metric]);

                return match ([$args['Granularity'], $args['TimePeriod']['Start'], $args['TimePeriod']['End']]) {
                    ['MONTHLY', '2026-11-01', '2026-11-11'] => self::groups('2026-11-01', '2026-11-11', self::NovemberToDate),
                    ['MONTHLY', '2026-10-01', '2026-11-01'] => self::groups('2026-10-01', '2026-11-01', self::October),
                    ['DAILY', '2026-11-01', '2026-11-11'] => ['ResultsByTime' => [
                        ['TimePeriod' => ['Start' => '2026-11-01', 'End' => '2026-11-02'], 'Total' => ['UnblendedCost' => ['Amount' => '3.1', 'Unit' => 'USD']]],
                        ['TimePeriod' => ['Start' => '2026-11-02', 'End' => '2026-11-03'], 'Total' => ['UnblendedCost' => ['Amount' => '2.996', 'Unit' => 'USD']]],
                    ]],
                };
            },
            'GetCostForecast' => function (array $args) use ($forecast, $inspect): array|Throwable {
                $inspect($args);

                return $forecast;
            },
        ];
    }
}
