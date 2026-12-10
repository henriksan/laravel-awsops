<?php

declare(strict_types=1);

namespace LaravelAwsOps\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Artisan\ArtisanRunStatus;

/**
 * One artisan command run from the console (RunArtisanCommand), in
 * ops.tables.artisan_runs.
 *
 * @property int $id
 * @property string|null $user_id
 * @property string|null $user_email
 * @property string $command_line
 * @property ArtisanRunStatus $status
 * @property int|null $exit_code
 * @property string|null $output
 * @property bool $cancel_requested
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class ArtisanRun extends Model
{
    protected $fillable = ['user_id', 'user_email', 'command_line', 'status', 'exit_code', 'output', 'cancel_requested', 'started_at', 'finished_at'];

    public function getTable(): string
    {
        $table = config('ops.tables.artisan_runs');

        return is_string($table) && $table !== '' ? $table : 'ops_artisan_runs';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ArtisanRunStatus::class,
            'exit_code' => 'integer',
            'cancel_requested' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isFinished(): bool
    {
        return $this->status->isFinal();
    }
}
