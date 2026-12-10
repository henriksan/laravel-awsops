<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

use Carbon\CarbonImmutable;

/**
 * One line of the Live logs page, its message already redacted.
 */
final readonly class LiveLogLine
{
    public function __construct(
        public string $id,
        public int $timestampMs,
        public string $source,
        public string $label,
        public string $logStream,
        public string $message,
    ) {}

    /** "<prefix>/<container>/<task id>" → "<task id>". */
    public function taskId(): string
    {
        $slash = strrpos($this->logStream, '/');

        return $slash === false ? $this->logStream : substr($this->logStream, $slash + 1);
    }

    /**
     * What the page's script gets.
     *
     * @return array{id: string, ts: int, time: string, at: string, source: string, label: string, node: string, task: string, message: string}
     */
    public function toArray(): array
    {
        $at = CarbonImmutable::createFromTimestampMs($this->timestampMs, 'UTC');

        return [
            'id' => $this->id,
            'ts' => $this->timestampMs,
            'time' => $at->format('H:i:s.v'),
            'at' => $at->format('Y-m-d H:i:s.v').' UTC',
            'source' => $this->source,
            'label' => $this->label,
            'node' => substr($this->taskId(), 0, 8),
            'task' => $this->taskId(),
            'message' => $this->message,
        ];
    }
}
