<?php

declare(strict_types=1);

namespace LaravelAwsOps\Models;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Keeps mass updates and deletes from going around AuditEntry's guards.
 *
 * @extends Builder<AuditEntry>
 */
class AuditEntryBuilder extends Builder
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): int
    {
        AuditEntry::assertOnlyMutableColumns(array_keys($values));

        return parent::update($values);
    }

    public function delete(): mixed
    {
        throw new LogicException('The audit log is append-only: rows are never deleted.');
    }

    public function forceDelete(): mixed
    {
        throw new LogicException('The audit log is append-only: rows are never deleted.');
    }

    public function truncate(): never
    {
        throw new LogicException('The audit log is append-only: it is never truncated.');
    }
}
