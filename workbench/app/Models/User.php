<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * The demo workbench's user: one operator with a confirmed TOTP secret,
 * as the default Operators (GuardOperators) reads it.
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

    protected $hidden = ['password', 'two_factor_secret', 'remember_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['two_factor_confirmed_at' => 'datetime'];
    }
}
