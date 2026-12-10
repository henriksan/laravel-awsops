<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

/**
 * The fixed Logs Insights queries. The operator picks one; the only free
 * text (LogQuery) goes in as an escaped string literal, never as syntax.
 */
enum QueryTemplate: string
{
    case Recent = 'recent';
    case Errors = 'errors';
    case Warnings = 'warnings';
    case FailedJobs = 'failed_jobs';

    public function label(): string
    {
        return match ($this) {
            self::Recent => 'All lines',
            self::Errors => 'Errors and exceptions',
            self::Warnings => 'Warnings',
            self::FailedJobs => 'Failed queue jobs',
        };
    }

    /**
     * The template's own filter stage, or null for none. Constant strings.
     */
    public function filterStage(): ?string
    {
        return match ($this) {
            self::Recent => null,
            self::Errors => 'filter @message like /(?i)(\.ERROR|\.CRITICAL|\.ALERT|\.EMERGENCY|exception|fatal error)/',
            self::Warnings => 'filter @message like /\.WARNING/',
            self::FailedJobs => 'filter @message like / FAIL(ED)?\b/',
        };
    }
}
