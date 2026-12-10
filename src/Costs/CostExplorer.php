<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;

/**
 * The three Cost Explorer reads of the console's costs view for one app,
 * each cached on its own (one entry per app, filter, query and period).
 * Every read is filtered by the app's cost allocation tags, or the whole
 * account when it has none. Cost Explorer bills every request (USD 0.01)
 * and refreshes its data only a few times a day, so a read reaches AWS only
 * when its entry is missing or $fresh is set (the console's rate-limited
 * Refresh). A successful read is kept for ops.costs.cache_hours, a failed
 * one for refresh_minutes.
 *
 * Amounts are decimal strings exactly as Cost Explorer sends them (summed
 * with BigDecimal, never floats), in USD.
 */
final class CostExplorer
{
    /**
     * The cost metric: what the Cost Explorer console shows by default, the
     * charges as they accrue. AmortizedCost would spread upfront
     * reservation / Savings Plan fees over their term, NetUnblendedCost
     * would subtract discounts and credits.
     */
    public const string Metric = 'UnblendedCost';

    /** The same metric in GetCostForecast's spelling. */
    public const string ForecastMetric = 'UNBLENDED_COST';

    public const string CacheKeyPrefix = 'ops:costs:';

    public const string NotEnabledMessage = 'Cost Explorer is not enabled for this AWS account. Enable it in the AWS console (Billing and Cost Management → Cost Explorer); its data appears within 24 hours.';

    public function __construct(private readonly AwsAppClients $aws) {}

    /**
     * The Cost Explorer filter for the app's cost allocation tags: null
     * without tags (the whole account), one Tags expression for one tag,
     * And over one Tags expression per tag (in config order) for several.
     *
     * @return array<string, mixed>|null
     */
    public static function filter(AwsApp $app): ?array
    {
        $expressions = [];

        foreach ($app->costTags as $key => $values) {
            $expressions[] = ['Tags' => ['Key' => $key, 'Values' => $values, 'MatchOptions' => ['EQUALS']]];
        }

        return match (count($expressions)) {
            0 => null,
            // And needs at least two expressions: AWS rejects it with one.
            1 => $expressions[0],
            default => ['And' => $expressions],
        };
    }

    /**
     * Cost per service over [start, end), one MONTHLY period.
     *
     * @return CostRead data: array<string, string> service => amount
     */
    public function costByService(CarbonImmutable $start, CarbonImmutable $end, bool $fresh = false): CostRead
    {
        return $this->cached('services:'.$start->toDateString().':'.$end->toDateString(), $fresh, function () use ($start, $end): array {
            $totals = [];

            foreach ($this->costAndUsagePages($start, $end, 'MONTHLY', [['Type' => 'DIMENSION', 'Key' => 'SERVICE']]) as $period) {
                foreach ($period['Groups'] ?? [] as $group) {
                    $service = (string) ($group['Keys'][0] ?? 'Unknown');
                    $amount = BigDecimal::of((string) ($group['Metrics'][self::Metric]['Amount'] ?? '0'));
                    $totals[$service] = (string) (isset($totals[$service]) ? BigDecimal::of($totals[$service])->plus($amount) : $amount);
                }
            }

            return $totals;
        });
    }

    /**
     * The total of each day in [start, end).
     *
     * @return CostRead data: array<string, string> Y-m-d => amount
     */
    public function dailyTotals(CarbonImmutable $start, CarbonImmutable $end, bool $fresh = false): CostRead
    {
        return $this->cached('daily:'.$start->toDateString().':'.$end->toDateString(), $fresh, function () use ($start, $end): array {
            $days = [];

            foreach ($this->costAndUsagePages($start, $end, 'DAILY') as $period) {
                $days[(string) $period['TimePeriod']['Start']] = (string) BigDecimal::of((string) ($period['Total'][self::Metric]['Amount'] ?? '0'));
            }

            return $days;
        });
    }

    /**
     * Cost Explorer's forecast of the total over [start, end); start must be
     * today or later. It fails while the account has too little history.
     *
     * @return CostRead data: string amount
     */
    public function forecast(CarbonImmutable $start, CarbonImmutable $end, bool $fresh = false): CostRead
    {
        return $this->cached('forecast:'.$start->toDateString().':'.$end->toDateString(), $fresh, function () use ($start, $end): string {
            $result = $this->aws->costExplorer()->getCostForecast($this->withFilter([
                'TimePeriod' => ['Start' => $start->toDateString(), 'End' => $end->toDateString()],
                'Metric' => self::ForecastMetric,
                'Granularity' => 'MONTHLY',
            ]));

            return (string) BigDecimal::of((string) ($result['Total']['Amount'] ?? '0'));
        });
    }

    /**
     * @param  list<array{Type: string, Key: string}>  $groupBy
     * @return list<array<string, mixed>> every ResultsByTime entry of every page
     */
    private function costAndUsagePages(CarbonImmutable $start, CarbonImmutable $end, string $granularity, array $groupBy = []): array
    {
        $arguments = [
            'TimePeriod' => ['Start' => $start->toDateString(), 'End' => $end->toDateString()],
            'Granularity' => $granularity,
            'Metrics' => [self::Metric],
        ];

        if ($groupBy !== []) {
            $arguments['GroupBy'] = $groupBy;
        }

        $arguments = $this->withFilter($arguments);
        $periods = [];
        $token = null;

        do {
            $result = $this->aws->costExplorer()->getCostAndUsage($arguments + ($token !== null ? ['NextPageToken' => $token] : []));
            array_push($periods, ...($result['ResultsByTime'] ?? []));
            $token = $result['NextPageToken'] ?? null;
        } while (is_string($token) && $token !== '');

        return $periods;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function withFilter(array $arguments): array
    {
        $filter = self::filter($this->aws->app);

        return $filter === null ? $arguments : $arguments + ['Filter' => $filter];
    }

    /**
     * The cache key of one query: per app and per filter, so two apps (or
     * one app's changed tags) never share an entry.
     */
    private function cacheKey(string $query): string
    {
        $filter = self::filter($this->aws->app);
        $filterKey = $filter === null ? 'all' : substr(hash('sha256', json_encode($filter, JSON_THROW_ON_ERROR)), 0, 16);

        return self::CacheKeyPrefix.$this->aws->app->id.':'.$filterKey.':'.$query;
    }

    /**
     * @param  Closure(): mixed  $read
     */
    private function cached(string $query, bool $fresh, Closure $read): CostRead
    {
        $key = $this->cacheKey($query);
        $hit = $fresh ? null : Cache::get($key);

        if (is_array($hit) && isset($hit['state'], $hit['at']) && ($state = ReadState::tryFrom((string) $hit['state'])) !== null) {
            return new CostRead(ReadOutcome::restored($state, $hit['data'] ?? null, $hit['message'] ?? null), CarbonImmutable::createFromTimestampUTC((int) $hit['at']));
        }

        // Cost Explorer's own "not enabled" refusal is an AccessDenied the read role cannot fix.
        $outcome = AwsRead::attempt('ce', $read, ['not enabled for cost explorer' => self::NotEnabledMessage]);
        $readAt = CarbonImmutable::now('UTC');

        // Plain values only: the cache never unserializes an object of ours.
        Cache::put($key, [
            'state' => $outcome->state->value,
            'data' => $outcome->data,
            'message' => $outcome->message,
            'at' => $readAt->getTimestamp(),
        ], $outcome->isOk() ? self::cacheSeconds() : self::failureCacheSeconds());

        return new CostRead($outcome, $readAt);
    }

    public static function cacheSeconds(): int
    {
        return max(1, (int) config('ops.costs.cache_hours', 6)) * 3600;
    }

    public static function failureCacheSeconds(): int
    {
        return self::refreshSeconds();
    }

    public static function refreshSeconds(): int
    {
        return max(1, (int) config('ops.costs.refresh_minutes', 10)) * 60;
    }
}
