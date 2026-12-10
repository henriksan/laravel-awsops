<?php

declare(strict_types=1);

namespace LaravelAwsOps\Alarms;

/**
 * A CloudWatch alarm's StateValue.
 */
enum AlarmState: string
{
    case Alarm = 'ALARM';
    case InsufficientData = 'INSUFFICIENT_DATA';
    case Ok = 'OK';

    public function label(): string
    {
        return match ($this) {
            self::Alarm => 'In alarm',
            self::InsufficientData => 'Insufficient data',
            self::Ok => 'OK',
        };
    }

    /** The badge colour name for the console. */
    public function color(): string
    {
        return match ($this) {
            self::Alarm => 'danger',
            self::InsufficientData => 'gray',
            self::Ok => 'success',
        };
    }
}
