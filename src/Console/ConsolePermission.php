<?php

declare(strict_types=1);

namespace LaravelAwsOps\Console;

use Illuminate\Contracts\Auth\Authenticatable;
use LaravelAwsOps\Contracts\Operators;

/**
 * What an operator may do in the console. Each permission is a Gate ability
 * named in ops.console.permissions.<value>, and is checked only through the
 * Operators contract. A missing key means its default name; a key set to
 * anything but a non-empty string denies.
 *
 * Fleet: add, re-scope and remove apps and rotate the console key.
 * Settings: the Settings page (infra mode, telemetry, APM, agent limits).
 */
enum ConsolePermission: string
{
    case View = 'view';
    case Operate = 'operate';
    case Artisan = 'artisan';
    case Secrets = 'secrets';
    case Costs = 'costs';
    case Fleet = 'fleet';
    case Settings = 'settings';

    /** @var array<string, string> permission value => default ability name */
    public const array Defaults = [
        'view' => 'infra_ops.view',
        'operate' => 'infra_ops.operate',
        'artisan' => 'infra_ops.artisan',
        'secrets' => 'infra_ops.secrets',
        'costs' => 'infra_ops.costs',
        'fleet' => 'infra_ops.fleet',
        'settings' => 'infra_ops.settings',
    ];

    /** The configured ability name, or null when it is set to something unusable. */
    public function ability(): ?string
    {
        $permissions = config('ops.console.permissions');

        if (! is_array($permissions) || ! array_key_exists($this->value, $permissions)) {
            return self::Defaults[$this->value];
        }

        $ability = $permissions[$this->value];

        return is_string($ability) && $ability !== '' ? $ability : null;
    }

    /** Null $operator means the current operator. */
    public function grantedTo(?Authenticatable $operator = null): bool
    {
        $ability = $this->ability();

        if ($ability === null) {
            return false;
        }

        return app(Operators::class)->can($ability, $operator);
    }
}
