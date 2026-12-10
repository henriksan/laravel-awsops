<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The Live logs page's reads: the newest events of the chosen sources (the
 * app's services with a log group), one FilterLogEvents per source and poll,
 * merged by time. Each poll asks from LagMillis before the newest event
 * already seen (CloudWatch can deliver a line a few seconds late) and drops
 * what it already returned, by event id. Every message is redacted here.
 */
final class LiveTail
{
    /** Lines the page keeps. */
    public const int MaxLines = 500;

    /** How far back each poll reads again, for late events. */
    public const int LagMillis = 10_000;

    /** The first poll: the last minute. */
    public const int FirstWindowMillis = 60_000;

    /** After a long pause, at most this far back. */
    public const int MaxWindowMillis = 300_000;

    /** Events per FilterLogEvents page, and pages per source and poll. */
    public const int PageLimit = 500;

    public const int MaxPages = 3;

    public const int MaxPatternLength = 200;

    public const int MaxMessageLength = 8_000;

    public function __construct(
        private readonly AwsAppClients $aws,
        private readonly LogRedactor $redactor,
    ) {}

    /**
     * The app's services that have a log group, in config order, then its
     * log sources (log groups registered without a service).
     *
     * @return array<string, array{label: string, log_group: string, stream_prefix: ?string}>
     */
    public static function sources(AwsApp $app): array
    {
        $sources = [];

        foreach ($app->services as $key => $service) {
            if ($service['log_group'] !== null) {
                $sources[$key] = [
                    'label' => $service['label'],
                    'log_group' => $service['log_group'],
                    'stream_prefix' => $service['stream_prefix'],
                ];
            }
        }

        foreach ($app->logSources as $key => $source) {
            // Service keys never contain ':' (log:n), so this only guards.
            $sources[$key] ??= $source;
        }

        return $sources;
    }

    /**
     * The free text as a CloudWatch filter pattern that matches it
     * literally: one quoted term, quotes and backslashes escaped, control
     * characters dropped. Null for no filter.
     */
    public static function filterPattern(string $text): ?string
    {
        $text = trim(mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text), 0, self::MaxPatternLength));

        if ($text === '') {
            return null;
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $text).'"';
    }

    /**
     * @param  list<string>  $sourceKeys
     */
    public function poll(array $sourceKeys, string $text, LiveTailCursor $cursor): LiveTailBatch
    {
        $now = CarbonImmutable::now()->getTimestampMs();
        $start = $cursor->sinceMs === null
            ? $now - self::FirstWindowMillis
            : max($cursor->sinceMs - self::LagMillis, $now - self::MaxWindowMillis);
        $pattern = self::filterPattern($text);
        $sources = array_intersect_key(self::sources($this->aws->app), array_flip($sourceKeys));

        $lines = [];
        $notices = [];

        foreach ($sources as $key => $source) {
            $outcome = $this->read($key, $source, $start, $pattern);

            if (! $outcome->isOk()) {
                $notices[$key] = $source['label'].': '.$outcome->message;

                continue;
            }

            /** @var array{lines: list<LiveLogLine>, truncated: bool} $read */
            $read = $outcome->data;

            if ($read['truncated']) {
                $notices[$key] = $source['label'].': busy, showing the first '.(self::PageLimit * self::MaxPages).' lines of this refresh.';
            }

            foreach ($read['lines'] as $line) {
                if (! isset($cursor->seen[$line->id])) {
                    $lines[$line->id] = $line;
                }
            }
        }

        usort($lines, fn (LiveLogLine $a, LiveLogLine $b): int => [$a->timestampMs, $a->id] <=> [$b->timestampMs, $b->id]);
        $lines = array_slice($lines, -self::MaxLines);

        return new LiveTailBatch($lines, $notices, $this->advance($cursor, $lines));
    }

    /**
     * @param  list<LiveLogLine>  $lines
     */
    private function advance(LiveTailCursor $cursor, array $lines): LiveTailCursor
    {
        $since = $cursor->sinceMs ?? 0;
        $seen = $cursor->seen;

        foreach ($lines as $line) {
            $seen[$line->id] = $line->timestampMs;
            $since = max($since, $line->timestampMs);
        }

        if ($since === 0) {
            return new LiveTailCursor(CarbonImmutable::now()->getTimestampMs() - self::LagMillis, []);
        }

        return new LiveTailCursor($since, array_filter($seen, fn (int $timestampMs): bool => $timestampMs >= $since - self::LagMillis));
    }

    /**
     * @param  array{label: string, log_group: string, stream_prefix: ?string}  $source
     * @return ReadOutcome data: array{lines: list<LiveLogLine>, truncated: bool}
     */
    private function read(string $key, array $source, int $startMs, ?string $pattern): ReadOutcome
    {
        return AwsRead::attempt('logs', function () use ($key, $source, $startMs, $pattern): array {
            $lines = [];
            $token = null;
            $pages = 0;

            do {
                $result = $this->aws->cloudWatchLogs()->filterLogEvents(array_filter([
                    'logGroupName' => $source['log_group'],
                    'logStreamNamePrefix' => $source['stream_prefix'],
                    'startTime' => $startMs,
                    'filterPattern' => $pattern,
                    'limit' => self::PageLimit,
                    'nextToken' => $token,
                ], fn (mixed $value): bool => $value !== null));

                foreach ($result['events'] ?? [] as $event) {
                    $lines[] = new LiveLogLine(
                        id: $key.':'.($event['eventId'] ?? ($event['logStreamName'] ?? '').'/'.($event['timestamp'] ?? '').'/'.md5((string) ($event['message'] ?? ''))),
                        timestampMs: (int) ($event['timestamp'] ?? 0),
                        source: $key,
                        label: $source['label'],
                        logStream: (string) ($event['logStreamName'] ?? ''),
                        message: $this->redactor->redact(mb_substr(rtrim((string) ($event['message'] ?? '')), 0, self::MaxMessageLength)),
                    );
                }

                $token = $result['nextToken'] ?? null;
                $pages++;
            } while ($token !== null && $pages < self::MaxPages);

            return ['lines' => $lines, 'truncated' => $token !== null];
        });
    }
}
