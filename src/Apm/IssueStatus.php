<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LaravelAwsOps\Contracts\Operators;
use RuntimeException;

/**
 * Resolves, ignores or reopens a NightOwl issue: the one write the
 * Application pages make. It goes through ops.apm.write_connection (the
 * read connection may only SELECT) and records the change in
 * nightowl_issue_activity as NightOwl's own API does. Without a write
 * connection it refuses before touching any database. The caller checks
 * Operate and the step-up and writes the audit. NightOwl reopens a
 * resolved issue when it recurs; an ignored one stays.
 */
class IssueStatus
{
    public const string NotConfigured = 'Issue status changes are not configured (ops.apm.write_connection).';

    /** ops.apm.write_connection, or null when status changes are not offered. */
    public static function connectionName(): ?string
    {
        $name = config('ops.apm.write_connection');

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    public function isConfigured(): bool
    {
        return self::connectionName() !== null;
    }

    /**
     * The change as the console's operator makes it in-process.
     *
     * @return string|null the previous status; null when the environment has no such issue
     *
     * @throws RuntimeException when no write connection is configured
     */
    public function change(string $environment, int $id, string $status, Authenticatable $operator): ?string
    {
        return $this->changeBy(
            $environment,
            $id,
            $status,
            (string) $operator->getAuthIdentifier(),
            app(Operators::class)->displayName($operator),
        );
    }

    /**
     * The change by a named actor: the console's operator (change()) or,
     * for the agent act (AppActs::setIssueStatus), the console key as the
     * user ("agent:{key id}") with the key in $meta. The user name is cut
     * to 255 characters; actor_meta records ['via' => 'laravel-awsops'] and
     * $meta.
     *
     * @param  array<string, scalar|null>  $meta
     * @return string|null the previous status; null when the environment has no such issue
     *
     * @throws RuntimeException when no write connection is configured
     */
    public function changeBy(string $environment, int $id, string $status, string $userId, ?string $userName, array $meta = []): ?string
    {
        if (! in_array($status, IssuesRead::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown issue status [{$status}].");
        }

        $connection = $this->connection();
        $userName = $userName === null ? null : mb_substr($userName, 0, 255);
        $actorMeta = json_encode(['via' => 'laravel-awsops', ...$meta]);

        return $connection->transaction(function (ConnectionInterface $db) use ($environment, $id, $status, $userId, $userName, $actorMeta): ?string {
            $previous = $db->selectOne('SELECT status FROM nightowl_issues WHERE id = ? AND environment = ? FOR UPDATE', [$id, $environment])?->status;

            if ($previous === null) {
                return null;
            }

            if ($previous === $status) {
                return (string) $previous;
            }

            $now = now()->utc()->format('Y-m-d H:i:s');

            $db->update('UPDATE nightowl_issues SET status = ?, updated_at = ? WHERE id = ?', [$status, $now, $id]);
            $db->insert(
                'INSERT INTO nightowl_issue_activity (issue_id, user_id, user_name, actor_type, actor_meta, action, old_value, new_value, created_at)'
                ." VALUES (?, ?, ?, 'user', ?, 'status_changed', ?, ?, ?)",
                [$id, $userId, $userName, $actorMeta, $previous, $status, $now],
            );

            return (string) $previous;
        });
    }

    /**
     * @throws RuntimeException when no write connection is configured
     */
    protected function connection(): ConnectionInterface
    {
        $name = self::connectionName() ?? throw new RuntimeException(self::NotConfigured);

        return DB::connection($name);
    }
}
