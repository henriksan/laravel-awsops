<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

use Carbon\CarbonImmutable;

final readonly class LogLine
{
    public function __construct(
        public ?CarbonImmutable $timestamp,
        public string $logStream,
        public string $message,
    ) {}

    /** "<prefix>/<container>/<task id>" → "<task id>". */
    public function taskId(): string
    {
        $slash = strrpos($this->logStream, '/');

        return $slash === false ? $this->logStream : substr($this->logStream, $slash + 1);
    }
}
