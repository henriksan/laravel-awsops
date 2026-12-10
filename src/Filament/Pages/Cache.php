<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Notifications\Notification;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Cache\ValkeyStatus;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The selected app's own cache store (driver, Redis INFO fields, key
 * count) read through its AppConnection, and forgetting one key through
 * AppWrites (Operate, a fresh step-up, audited here and, for a paired app,
 * on the app). Below: the Valkey groups of the app's AWS mapping
 * (redis_groups): ElastiCache state, metrics and Redis INFO of each.
 */
class Cache extends OpsPage
{
    use AuditsPageViews;
    use ConfirmsStepUp;
    use ScopedToApp;

    /** Fields of the app's cache read shown, in order (CacheReader::InfoFields and keys). */
    public const array AppCacheFields = [
        'redis_version' => 'Version',
        'uptime_in_seconds' => 'Uptime (s)',
        'used_memory' => 'Memory used (bytes)',
        'used_memory_peak' => 'Peak memory (bytes)',
        'maxmemory' => 'Max memory (bytes)',
        'maxmemory_policy' => 'Eviction policy',
        'connected_clients' => 'Clients',
        'keyspace_hits' => 'Keyspace hits',
        'keyspace_misses' => 'Keyspace misses',
        'evicted_keys' => 'Evicted keys',
        'expired_keys' => 'Expired keys',
        'keys' => 'Keys',
    ];

    /** INFO fields shown, in order. */
    public const array InfoFields = [
        'redis_version' => 'Version',
        'used_memory_human' => 'Memory used',
        'used_memory_peak_human' => 'Peak memory',
        'maxmemory_human' => 'Max memory',
        'maxmemory_policy' => 'Eviction policy',
        'mem_fragmentation_ratio' => 'Fragmentation ratio',
        'connected_clients' => 'Clients',
        'blocked_clients' => 'Blocked clients',
        'instantaneous_ops_per_sec' => 'Ops/s',
        'keyspace_hits' => 'Keyspace hits',
        'keyspace_misses' => 'Keyspace misses',
        'expired_keys' => 'Expired keys',
        'evicted_keys' => 'Evicted keys',
        'rejected_connections' => 'Rejected connections',
    ];

    protected string $view = 'ops::pages.cache';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-bolt';

    protected static ?string $title = 'Cache';

    protected static ?string $slug = 'cache';

    protected static ?int $navigationSort = 40;

    public string $forgetKey = '';

    /** This request's read of the app's cache (each render reads once). */
    protected ?ReadOutcome $appCacheOutcome = null;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewCache;
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    /**
     * Each of the current app's Valkey groups, in config order.
     *
     * @return array<string, array{label: string, group: ReadOutcome, metrics: ?ReadOutcome, info: ReadOutcome, warnPercent: float}>
     */
    public function groups(): array
    {
        $app = app(CurrentApp::class)->app();
        $valkey = $this->reads()->valkey();

        if ($app === null || $valkey === null) {
            return [];
        }

        $groups = [];

        foreach ($app->redisGroups as $key => $config) {
            $group = $valkey->group($key);

            $groups[$key] = [
                'label' => $config['label'],
                'group' => $group,
                'metrics' => $group->isOk() ? $valkey->metrics($key, $group->data) : null,
                'info' => $valkey->info($key),
                'warnPercent' => ValkeyStatus::memoryWarningPercent($app, $key),
            ];
        }

        return $groups;
    }

    public function canOperate(): bool
    {
        return ConsolePermission::Operate->grantedTo();
    }

    public function actionsUnlocked(): bool
    {
        return $this->canOperate() && $this->isSteppedUp();
    }

    /** The selected app's display name. */
    public function appName(): string
    {
        return $this->connection()?->name() ?? $this->app;
    }

    /** The selected app's own cache store (the CacheReader shape). */
    public function appCache(): ReadOutcome
    {
        return $this->appCacheOutcome ??= $this->connection()?->cache()
            ?? ReadOutcome::unavailable("There is no app {$this->app}.");
    }

    public function forgetCacheKey(): void
    {
        $connection = $this->connection();

        if ($connection === null) {
            $this->notify(ActResult::refused("There is no app {$this->app}."));

            return;
        }

        $key = $this->forgetKey;
        $valid = AppActs::cacheKeyProblem($key) === null;

        $result = app(AppWrites::class)->perform(
            $connection,
            AuditAction::AppCacheForget,
            ConsolePermission::Operate,
            // A refused key (control characters, too long) never reaches the audit log.
            target: $valid ? $key : null,
            details: [],
            act: static fn (OperatorAct $act): ActResult => $connection->forgetCacheKey($key, $act),
            check: static fn (): ?string => $valid ? null : 'Not a key the app forgets.',
        );

        if ($result->isSucceeded()) {
            $this->forgetKey = '';
        }

        $this->appCacheOutcome = null;
        $this->notify($result);
    }

    private function notify(ActResult $result): void
    {
        $notification = Notification::make()->body($result->message);

        if ($result->isSucceeded()) {
            $notification->title('Done')->success();
        } else {
            $notification->title($result->isRefused() ? 'Refused' : 'Failed')->danger()->persistent();
        }

        $notification->send();
    }
}
