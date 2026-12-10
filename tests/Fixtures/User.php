<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A host app user, as the default Operators sees it. Tests use only
 * example.test addresses.
 *
 * @property int $id
 * @property string|null $name
 * @property string|null $email
 * @property string|null $two_factor_secret
 */
final class User extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password', 'two_factor_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['two_factor_confirmed_at' => 'datetime'];
    }
}
