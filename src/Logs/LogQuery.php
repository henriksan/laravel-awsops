<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

use InvalidArgumentException;

/**
 * Builds the Logs Insights query string from a template. The operator's
 * text and the task id go in only as double-quoted string literals, escaped
 * here, so neither can add a stage, a command or a regex.
 */
final class LogQuery
{
    public const int MaxRows = 1000;

    public const int MaxTextLength = 200;

    public static function build(QueryTemplate $template, ?string $text = null, ?string $taskId = null, int $limit = self::MaxRows): string
    {
        $stages = ['fields @timestamp, @logStream, @message'];

        if (($templateFilter = $template->filterStage()) !== null) {
            $stages[] = $templateFilter;
        }

        if ($taskId !== null && $taskId !== '') {
            if (! self::isTaskId($taskId)) {
                throw new InvalidArgumentException('Not an ECS task id.');
            }

            $stages[] = 'filter @logStream like '.self::literal('/'.$taskId);
        }

        $text = self::cleanText($text);

        if ($text !== '') {
            $stages[] = 'filter @message like '.self::literal($text);
        }

        $stages[] = 'sort @timestamp desc';
        $stages[] = 'limit '.self::clampLimit($limit);

        return implode("\n| ", $stages);
    }

    public static function clampLimit(int $limit): int
    {
        return max(1, min(self::MaxRows, $limit));
    }

    public static function isTaskId(string $taskId): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $taskId) === 1;
    }

    /**
     * Control characters (newlines included) become spaces; length capped.
     */
    public static function cleanText(?string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $text) ?? '';

        return mb_substr(trim($text), 0, self::MaxTextLength);
    }

    /**
     * A double-quoted Insights string literal: backslash and double quote
     * are escaped, so the value can never close the literal.
     */
    public static function literal(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
