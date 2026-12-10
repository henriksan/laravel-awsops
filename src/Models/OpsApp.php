<?php

declare(strict_types=1);

namespace LaravelAwsOps\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Fleet\AppStatus;

/**
 * One paired app in the console's fleet registry, in ops.tables.apps. This
 * console itself is the reserved key "self" and is never stored.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string $base_url
 * @property string $environment
 * @property string $agent_public_key
 * @property string $agent_key_id
 * @property array<int, mixed> $scopes
 * @property string|null $aws_cluster
 * @property array<int, mixed>|null $aws_services
 * @property array<int, mixed>|null $aws_log_groups
 * @property array<int, mixed>|null $aws_queues
 * @property string|null $aws_role_arn
 * @property AppStatus $status
 * @property string|null $untrusted_reason
 * @property Carbon|null $last_seen_at
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OpsApp extends Model
{
    public const string SelfKey = 'self';

    /**
     * The first segments of console routes with more than one segment
     * (Horizon {path}/horizon) and of those that had one: an app key may
     * not be one. The APM pages lived at {path}/application until Sprint 8
     * and are now {path}/{app}/application; `application` stays reserved,
     * since removing a reserved key is not additive and an old link must
     * never resolve to an app.
     */
    public const array RouteReservedKeys = ['application', 'horizon'];

    /** Keys the registry never stores. */
    public const array ReservedKeys = [self::SelfKey, ...self::RouteReservedKeys];

    protected $fillable = [
        'key', 'name', 'base_url', 'environment', 'agent_public_key', 'agent_key_id', 'scopes',
        'aws_cluster', 'aws_services', 'aws_log_groups', 'aws_queues', 'aws_role_arn',
        'status', 'untrusted_reason', 'last_seen_at', 'created_by', 'updated_by',
    ];

    /**
     * The {app} route parameter's requirement: an app key that is not the
     * first segment of a multi-segment console route.
     */
    public static function routeKeyPattern(): string
    {
        return '(?!(?:'.implode('|', array_map(static fn (string $key): string => preg_quote($key, '/'), self::RouteReservedKeys)).')/)[a-z0-9][a-z0-9_-]{0,39}';
    }

    public function getTable(): string
    {
        $table = config('ops.tables.apps');

        return is_string($table) && $table !== '' ? $table : 'ops_apps';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'aws_services' => 'array',
            'aws_log_groups' => 'array',
            'aws_queues' => 'array',
            'status' => AppStatus::class,
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * The known scopes the console may send to this app, in enum order.
     *
     * @return list<Scope>
     */
    public function grantedScopes(): array
    {
        return Scope::listFrom($this->scopes);
    }

    public function isTrusted(): bool
    {
        return $this->status === AppStatus::Trusted;
    }

    public function isSelf(): bool
    {
        return $this->key === self::SelfKey;
    }
}
