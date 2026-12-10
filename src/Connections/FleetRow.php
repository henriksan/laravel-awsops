<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

/**
 * One app's row on the Fleet page: who it is, how far the console got
 * reading it (reach, with an optional note) and the values it read. Plain
 * scalars only, so a Livewire component can keep it as state.
 */
final readonly class FleetRow
{
    /** @var list<string> */
    public const array Reaches = ['loading', 'ok', 'unreachable', 'not_answering', 'refused', 'untrusted', 'untrusted_answer', 'degraded', 'slow'];

    /** @var list<string> */
    public const array Statuses = ['local', 'trusted', 'untrusted'];

    public function __construct(
        public string $key,
        public string $name,
        public string $environment,
        public string $status,
        public string $reach = 'loading',
        public ?string $note = null,
        public ?string $database = null,
        public ?string $cache = null,
        public ?int $queueDepth = null,
        public ?int $failedJobs = null,
        public ?float $errorRate = null,
        public ?string $deployCommit = null,
        public ?int $openAlarms = null,
        public ?string $alarmsNote = null,
    ) {}

    public function isLocal(): bool
    {
        return $this->status === 'local';
    }

    /**
     * @return array{key: string, name: string, environment: string, status: string, reach: string, note: ?string, database: ?string, cache: ?string, queueDepth: ?int, failedJobs: ?int, errorRate: ?float, deployCommit: ?string, openAlarms: ?int, alarmsNote: ?string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'environment' => $this->environment,
            'status' => $this->status,
            'reach' => $this->reach,
            'note' => $this->note,
            'database' => $this->database,
            'cache' => $this->cache,
            'queueDepth' => $this->queueDepth,
            'failedJobs' => $this->failedJobs,
            'errorRate' => $this->errorRate,
            'deployCommit' => $this->deployCommit,
            'openAlarms' => $this->openAlarms,
            'alarmsNote' => $this->alarmsNote,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $string = static fn (string $key): ?string => is_string($row[$key] ?? null) ? $row[$key] : null;
        $int = static fn (string $key): ?int => is_int($row[$key] ?? null) ? $row[$key] : null;
        $status = $string('status');
        $reach = $string('reach');
        $rate = $row['errorRate'] ?? null;

        return new self(
            key: $string('key') ?? '',
            name: $string('name') ?? '',
            environment: $string('environment') ?? '',
            status: in_array($status, self::Statuses, true) ? $status : 'untrusted',
            reach: in_array($reach, self::Reaches, true) ? $reach : 'loading',
            note: $string('note'),
            database: $string('database'),
            cache: $string('cache'),
            queueDepth: $int('queueDepth'),
            failedJobs: $int('failedJobs'),
            errorRate: is_int($rate) || is_float($rate) ? (float) $rate : null,
            deployCommit: $string('deployCommit'),
            openAlarms: $int('openAlarms'),
            alarmsNote: $string('alarmsNote'),
        );
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function with(array $changes): self
    {
        return self::fromArray([...$this->toArray(), ...$changes]);
    }
}
