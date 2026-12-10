<?php

declare(strict_types=1);

namespace LaravelAwsOps\Models;

use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Audit\AuditAction;
use LogicException;

/**
 * One row of the console's audit log (ops.tables.audit). Append-only: a row
 * is never deleted, and only the settle columns of a pending write
 * (MutableColumns) may change later. Guarded on the model and on its query
 * builder (mass update and delete).
 *
 * @property int $id
 * @property string|null $user_id
 * @property string|null $user_email
 * @property string $action
 * @property string|null $target
 * @property string|null $reason
 * @property array<string, mixed>|null $details
 * @property string $status
 * @property string|null $step_up_method
 * @property string $ip
 * @property string $user_agent
 * @property Carbon $created_at
 * @property Carbon|null $finished_at
 */
#[UseEloquentBuilder(AuditEntryBuilder::class)]
class AuditEntry extends Model
{
    /** @var list<string> */
    public const array MutableColumns = ['status', 'finished_at'];

    public const null UPDATED_AT = null;

    protected $guarded = ['id'];

    public function getTable(): string
    {
        $table = config('ops.tables.audit');

        return is_string($table) && $table !== '' ? $table : 'ops_audit';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'details' => 'array',
            'created_at' => 'datetime',
            'finished_at' => 'datetime',
            'status' => 'string',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (AuditEntry $entry): void {
            self::assertOnlyMutableColumns(array_keys($entry->getDirty()));
        });

        static::deleting(static function (): never {
            throw new LogicException('The audit log is append-only: rows are never deleted.');
        });
    }

    /**
     * @param  list<string>  $columns
     */
    public static function assertOnlyMutableColumns(array $columns): void
    {
        $forbidden = array_diff($columns, self::MutableColumns);

        if ($forbidden !== []) {
            throw new LogicException('The audit log is append-only: '.implode(', ', $forbidden).' cannot change.');
        }
    }

    public function actionEnum(): ?AuditAction
    {
        return AuditAction::tryFrom($this->action);
    }
}
