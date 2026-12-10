<?php

declare(strict_types=1);

namespace LaravelAwsOps\Alarms;

use Carbon\CarbonImmutable;

/**
 * One state change of an alarm (DescribeAlarmHistory, StateUpdate).
 */
final readonly class AlarmHistoryItem
{
    public function __construct(
        public string $alarmName,
        public ?CarbonImmutable $at,
        public ?AlarmState $from,
        public ?AlarmState $to,
        public string $summary,
    ) {}
}
