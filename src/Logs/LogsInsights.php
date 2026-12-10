<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\Result;
use Carbon\CarbonImmutable;
use Closure;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * Runs a fixed Logs Insights query on one of the app's service log groups:
 * at most 24 h back and 1,000 rows. Every line is redacted before it leaves here.
 */
final class LogsInsights
{
    public const int MaxRangeHours = 24;

    /** How long to wait for Insights before stopping the query. */
    public const int MaxWaitSeconds = 25;

    /** @var Closure(int): void */
    private Closure $sleep;

    /**
     * @param  (Closure(int): void)|null  $sleep  microseconds; tests pass a no-op
     */
    public function __construct(
        private readonly AwsAppClients $aws,
        private readonly LogRedactor $redactor,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} the range actually queried
     */
    public static function clampRange(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $now = CarbonImmutable::now();
        $to = $to->greaterThan($now) ? $now : $to;

        if ($from->greaterThanOrEqualTo($to)) {
            $from = $to->subMinutes(15);
        }

        if ($from->lessThan($to->subHours(self::MaxRangeHours))) {
            $from = $to->subHours(self::MaxRangeHours);
        }

        return [$from, $to];
    }

    /**
     * @return ReadOutcome data: LogResult
     */
    public function query(
        string $service,
        QueryTemplate $template,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?string $text = null,
        ?string $taskId = null,
        int $limit = LogQuery::MaxRows,
    ): ReadOutcome {
        $logGroup = LiveTail::sources($this->aws->app)[$service]['log_group'] ?? null;

        if ($logGroup === null) {
            return ReadOutcome::unavailable("Unknown service {$service}.");
        }

        [$from, $to] = self::clampRange($from, $to);
        $limit = LogQuery::clampLimit($limit);
        $queryString = LogQuery::build($template, $text, $taskId, $limit);

        return AwsRead::attempt('logs', function () use ($logGroup, $from, $to, $limit, $queryString): LogResult {
            $logs = $this->aws->cloudWatchLogs();

            $queryId = (string) $logs->startQuery([
                'logGroupNames' => [$logGroup],
                'startTime' => $from->getTimestamp(),
                'endTime' => $to->getTimestamp(),
                'queryString' => $queryString,
                'limit' => $limit,
            ])['queryId'];

            [$result, $status] = $this->await($logs, $queryId);

            return new LogResult(
                lines: $this->lines($result['results'] ?? [], $limit),
                from: $from,
                to: $to,
                status: $status,
                recordsScanned: (float) ($result['statistics']['recordsScanned'] ?? 0),
            );
        });
    }

    /**
     * Runs a stats query (numbers, no log lines) on a log group that is not
     * an app's: Container Insights' performance events, which carry task
     * metrics and no request data, so nothing is redacted. Each row comes
     * back as field => value.
     *
     * @return ReadOutcome data: InsightsRows
     */
    public function statsRows(string $logGroup, string $queryString, CarbonImmutable $from, CarbonImmutable $to, int $limit = 10_000): ReadOutcome
    {
        [$from, $to] = self::clampRange($from, $to);

        return AwsRead::attempt('logs', function () use ($logGroup, $queryString, $from, $to, $limit): InsightsRows {
            $logs = $this->aws->cloudWatchLogs();

            $queryId = (string) $logs->startQuery([
                'logGroupNames' => [$logGroup],
                'startTime' => $from->getTimestamp(),
                'endTime' => $to->getTimestamp(),
                'queryString' => $queryString,
                'limit' => $limit,
            ])['queryId'];

            [$result, $status] = $this->await($logs, $queryId);

            $rows = [];

            foreach ($result['results'] ?? [] as $row) {
                $fields = [];

                foreach ($row as $field) {
                    $fields[(string) ($field['field'] ?? '')] = (string) ($field['value'] ?? '');
                }

                $rows[] = $fields;
            }

            return new InsightsRows($rows, $status, (float) ($result['statistics']['recordsScanned'] ?? 0));
        });
    }

    /**
     * Polls the query until it ends, backing off from 250 ms to 2 s, and
     * stops it after MaxWaitSeconds (status Timeout, the rows so far).
     *
     * @return array{0: Result<string, mixed>|array<string, mixed>, 1: string} the last GetQueryResults and the status
     */
    private function await(CloudWatchLogsClient $logs, string $queryId): array
    {
        $deadline = CarbonImmutable::now()->addSeconds(self::MaxWaitSeconds);
        $wait = 250_000;

        while (true) {
            $result = $logs->getQueryResults(['queryId' => $queryId]);
            $status = (string) ($result['status'] ?? 'Unknown');

            if (! in_array($status, ['Scheduled', 'Running'], true)) {
                return [$result, $status];
            }

            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                $logs->stopQuery(['queryId' => $queryId]);

                return [$result, 'Timeout'];
            }

            ($this->sleep)($wait);
            $wait = min($wait * 2, 2_000_000);
        }
    }

    /**
     * @param  iterable<list<array{field?: string, value?: string}>>  $rows
     * @return list<LogLine>
     */
    private function lines(iterable $rows, int $limit): array
    {
        $lines = [];

        foreach ($rows as $row) {
            if (count($lines) >= $limit) {
                break;
            }

            $fields = [];

            foreach ($row as $field) {
                $fields[$field['field'] ?? ''] = (string) ($field['value'] ?? '');
            }

            $lines[] = new LogLine(
                timestamp: AwsValue::time(isset($fields['@timestamp']) ? $fields['@timestamp'].' UTC' : null),
                logStream: $fields['@logStream'] ?? '',
                message: $this->redactor->redact($fields['@message'] ?? ''),
            );
        }

        return $lines;
    }
}
