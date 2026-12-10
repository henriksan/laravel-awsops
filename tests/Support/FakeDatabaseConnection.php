<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Illuminate\Database\Connection;
use PDO;
use RuntimeException;

/**
 * A connection that claims another driver and answers select() from a map
 * of SQL fragments to rows (the first fragment contained in the SQL wins).
 * It records every SQL it receives.
 */
final class FakeDatabaseConnection extends Connection
{
    /** @var list<string> */
    public array $selects = [];

    /**
     * @param  array<string, list<array<string, mixed>>>  $rowsBySqlFragment
     */
    public function __construct(
        private readonly string $driver,
        private readonly array $rowsBySqlFragment = [],
        private readonly bool $failSelects = false,
    ) {
        parent::__construct(new PDO('sqlite::memory:'), 'fake', '', ['name' => 'fake', 'driver' => $driver]);
    }

    public function getDriverName(): string
    {
        return $this->driver;
    }

    public function getServerVersion(): string
    {
        return '8.0.36-fake';
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $this->selects[] = (string) $query;

        if ($this->failSelects) {
            throw new RuntimeException('select failed');
        }

        foreach ($this->rowsBySqlFragment as $fragment => $rows) {
            if (str_contains((string) $query, $fragment)) {
                return array_map(static fn (array $row): object => (object) $row, $rows);
            }
        }

        return [];
    }
}
