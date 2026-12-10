<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

use Illuminate\Database\Eloquent\Model;

/**
 * One encrypted package setting.
 *
 * @internal
 *
 * @property string $key
 * @property string $value
 */
final class Setting extends Model
{
    protected $guarded = [];

    protected $hidden = ['value'];

    public function getTable(): string
    {
        $table = config('ops.tables.settings');

        return is_string($table) && $table !== '' ? $table : 'ops_settings';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
