<?php

declare(strict_types=1);

namespace LaravelAwsOps\Alarms;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The app's CloudWatch alarms (names starting with one of its alarm_prefixes)
 * and their recent state changes. Reads only: cloudwatch:DescribeAlarms and
 * cloudwatch:DescribeAlarmHistory. Each app's reads are cached under its own
 * key.
 *
 * DescribeAlarms is read once per prefix, up to MaxPages pages each, so an
 * app with overlapping prefixes reads the overlap more than once (each alarm
 * is listed once). An app without prefixes reads nothing: a DescribeAlarms
 * call without a prefix would list every alarm in the account.
 *
 * The console shares one cached read per app (CacheSeconds), so many open
 * tabs ask CloudWatch at most twice a minute.
 */
final class CloudWatchAlarms
{
    public const string CacheKey = 'ops:alarms';

    public const string HistoryCacheKey = 'ops:alarm-history';

    public const int CacheSeconds = 30;

    public const int HistoryHours = 24;

    /** Pages of 100 read at most per prefix (alarms) or per call (history). */
    public const int MaxPages = 5;

    public const string NoPrefixes = 'No alarm prefixes are configured for this app.';

    public function __construct(private readonly AwsAppClients $aws) {}

    public static function cacheKey(AwsApp $app): string
    {
        return self::CacheKey.':'.$app->id;
    }

    public static function historyCacheKey(AwsApp $app): string
    {
        return self::HistoryCacheKey.':'.$app->id;
    }

    /**
     * Straight from CloudWatch, sorted: in alarm first, then by name.
     *
     * @return ReadOutcome data: list<Alarm>
     */
    public function alarms(): ReadOutcome
    {
        $prefixes = $this->aws->app->alarmPrefixes;

        if ($prefixes === []) {
            return ReadOutcome::unavailable(self::NoPrefixes);
        }

        return AwsRead::attempt('cloudwatch', function () use ($prefixes): array {
            /** @var array<string, Alarm> $alarms */
            $alarms = [];

            foreach ($prefixes as $prefix) {
                $token = null;
                $pages = 0;

                do {
                    $result = $this->aws->cloudWatch()->describeAlarms(array_filter([
                        'AlarmNamePrefix' => $prefix,
                        'AlarmTypes' => ['MetricAlarm', 'CompositeAlarm'],
                        'MaxRecords' => 100,
                        'NextToken' => $token,
                    ], fn (mixed $value): bool => $value !== null && $value !== ''));

                    foreach ($result['MetricAlarms'] ?? [] as $alarm) {
                        $alarms[(string) $alarm['AlarmName']] ??= self::metricAlarm($alarm);
                    }

                    foreach ($result['CompositeAlarms'] ?? [] as $alarm) {
                        $alarms[(string) $alarm['AlarmName']] ??= self::compositeAlarm($alarm);
                    }

                    $token = $result['NextToken'] ?? null;
                    $pages++;
                } while (is_string($token) && $token !== '' && $pages < self::MaxPages);
            }

            return self::sorted(array_values($alarms));
        });
    }

    /**
     * alarms(), read at most once per CacheSeconds; a failure is kept as
     * long, so a refused or slow CloudWatch is not asked on every page view.
     *
     * @return ReadOutcome data: list<Alarm>
     */
    public function cachedAlarms(): ReadOutcome
    {
        return $this->cached(self::cacheKey($this->aws->app), fn (): ReadOutcome => $this->alarms());
    }

    /**
     * State changes of the app's alarms over the last HistoryHours, newest
     * first. DescribeAlarmHistory has no name-prefix filter, so the
     * account's history is read and filtered here to names starting with any
     * of the app's prefixes.
     *
     * @return ReadOutcome data: list<AlarmHistoryItem>
     */
    public function history(): ReadOutcome
    {
        $prefixes = $this->aws->app->alarmPrefixes;

        if ($prefixes === []) {
            return ReadOutcome::unavailable(self::NoPrefixes);
        }

        return AwsRead::attempt('cloudwatch', function () use ($prefixes): array {
            $end = CarbonImmutable::now();
            $items = [];
            $token = null;
            $pages = 0;

            do {
                $result = $this->aws->cloudWatch()->describeAlarmHistory(array_filter([
                    'AlarmTypes' => ['MetricAlarm', 'CompositeAlarm'],
                    'HistoryItemType' => 'StateUpdate',
                    'StartDate' => $end->subHours(self::HistoryHours),
                    'EndDate' => $end,
                    'ScanBy' => 'TimestampDescending',
                    'MaxRecords' => 100,
                    'NextToken' => $token,
                ], fn (mixed $value): bool => $value !== null));

                foreach ($result['AlarmHistoryItems'] ?? [] as $item) {
                    if (self::matchesAny((string) ($item['AlarmName'] ?? ''), $prefixes)) {
                        $items[] = self::historyItem($item);
                    }
                }

                $token = $result['NextToken'] ?? null;
                $pages++;
            } while (is_string($token) && $token !== '' && $pages < self::MaxPages);

            usort($items, fn (AlarmHistoryItem $a, AlarmHistoryItem $b): int => ($b->at?->getTimestamp() ?? 0) <=> ($a->at?->getTimestamp() ?? 0));

            return $items;
        });
    }

    /**
     * history(), read at most once per CacheSeconds.
     *
     * @return ReadOutcome data: list<AlarmHistoryItem>
     */
    public function cachedHistory(): ReadOutcome
    {
        return $this->cached(self::historyCacheKey($this->aws->app), fn (): ReadOutcome => $this->history());
    }

    /**
     * A link to the alarm in the CloudWatch console, in the app's region.
     */
    public function consoleUrl(string $alarmName): string
    {
        $region = $this->aws->app->region;

        return "https://{$region}.console.aws.amazon.com/cloudwatch/home?region={$region}#alarmsV2:alarm/".rawurlencode($alarmName);
    }

    /**
     * @param  Closure(): ReadOutcome  $read
     */
    private function cached(string $key, Closure $read): ReadOutcome
    {
        $cached = Cache::get($key);

        if ($cached instanceof ReadOutcome) {
            return $cached;
        }

        $outcome = $read();

        Cache::put($key, $outcome, self::CacheSeconds);

        return $outcome;
    }

    /**
     * @param  list<string>  $prefixes
     */
    private static function matchesAny(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $alarm
     */
    private static function metricAlarm(array $alarm): Alarm
    {
        return new Alarm(
            name: (string) $alarm['AlarmName'],
            state: AlarmState::tryFrom((string) ($alarm['StateValue'] ?? '')) ?? AlarmState::InsufficientData,
            reason: $alarm['StateReason'] ?? null,
            description: $alarm['AlarmDescription'] ?? null,
            namespace: $alarm['Namespace'] ?? null,
            metric: $alarm['MetricName'] ?? ((isset($alarm['Metrics']) && $alarm['Metrics'] !== []) ? 'metric math' : null),
            statistic: $alarm['Statistic'] ?? $alarm['ExtendedStatistic'] ?? null,
            comparison: $alarm['ComparisonOperator'] ?? null,
            threshold: isset($alarm['Threshold']) ? (float) $alarm['Threshold'] : null,
            updatedAt: AwsValue::time($alarm['StateUpdatedTimestamp'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $alarm
     */
    private static function compositeAlarm(array $alarm): Alarm
    {
        return new Alarm(
            name: (string) $alarm['AlarmName'],
            state: AlarmState::tryFrom((string) ($alarm['StateValue'] ?? '')) ?? AlarmState::InsufficientData,
            reason: $alarm['StateReason'] ?? null,
            description: $alarm['AlarmDescription'] ?? null,
            namespace: null,
            metric: null,
            statistic: null,
            comparison: null,
            threshold: null,
            updatedAt: AwsValue::time($alarm['StateUpdatedTimestamp'] ?? null),
            composite: true,
            rule: $alarm['AlarmRule'] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function historyItem(array $item): AlarmHistoryItem
    {
        $data = json_decode((string) ($item['HistoryData'] ?? ''), true);
        $data = is_array($data) ? $data : [];

        return new AlarmHistoryItem(
            alarmName: (string) $item['AlarmName'],
            at: AwsValue::time($item['Timestamp'] ?? null),
            from: AlarmState::tryFrom((string) ($data['oldState']['stateValue'] ?? '')),
            to: AlarmState::tryFrom((string) ($data['newState']['stateValue'] ?? '')),
            summary: (string) ($item['HistorySummary'] ?? ''),
        );
    }

    /**
     * @param  list<Alarm>  $alarms
     * @return list<Alarm>
     */
    private static function sorted(array $alarms): array
    {
        $rank = fn (Alarm $alarm): int => match ($alarm->state) {
            AlarmState::Alarm => 0,
            AlarmState::InsufficientData => 1,
            AlarmState::Ok => 2,
        };

        usort($alarms, fn (Alarm $a, Alarm $b): int => [$rank($a), $a->name] <=> [$rank($b), $b->name]);

        return $alarms;
    }
}
