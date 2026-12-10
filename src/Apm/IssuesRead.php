<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Illuminate\Database\ConnectionInterface;
use LaravelAwsOps\Support\ReadOutcome;
use stdClass;

/**
 * NightOwl's issues: exceptions grouped by fingerprint (type exception) and
 * the agent's threshold breaches (type performance), with their status
 * (open, resolved, ignored). An exception issue's group_hash is the
 * fingerprint its occurrences and rollups carry.
 */
class IssuesRead
{
    public const LIST = 200;

    public const OCCURRENCES = 20;

    public const STATUSES = ['open', 'resolved', 'ignored'];

    public function __construct(private readonly NightOwlDatabase $nightOwl) {}

    /**
     * The environment's issues last seen in the scope, newest first, with how often
     * each occurred in it. $status: open, resolved, ignored or null for all.
     *
     * @return ReadOutcome holding list<array{id: int, type: string, subtype: ?string, status: string, class: string, message: string, first_seen: string, last_seen: string, occurrences: int, in_range: int}>
     */
    public function issues(ApmScope $scope, ?string $status): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($scope, $status): array {
            $bindings = [...Rollups::where($scope), $scope->environment, $scope->from->format('Y-m-d H:i:s')];
            $statusSql = '';

            if (in_array($status, self::STATUSES, true)) {
                $statusSql = ' AND i.status = ?';
                $bindings[] = $status;
            }

            $rows = Rollups::rows($db->select(
                'SELECT i.id, i.type, i.subtype, i.status, i.exception_class, i.exception_message, i.first_seen_at, i.last_seen_at, i.occurrences_count,'
                .' COALESCE(r.calls, 0) AS in_range'
                .' FROM nightowl_issues i'
                .' LEFT JOIN (SELECT fingerprint, SUM(call_count) AS calls FROM '.$scope->table('exception')
                .' WHERE '.Rollups::whereSql().' GROUP BY fingerprint) r ON r.fingerprint = i.group_hash'
                .' WHERE i.environment = ? AND i.last_seen_at >= ?'.$statusSql
                .' ORDER BY i.last_seen_at DESC LIMIT '.self::LIST,
                $bindings,
            ));

            return array_map(fn (stdClass $row): array => [
                'id' => (int) $row->id,
                'type' => (string) $row->type,
                'subtype' => $row->subtype,
                'status' => (string) $row->status,
                'class' => (string) $row->exception_class,
                'message' => (string) $row->exception_message,
                'first_seen' => (string) $row->first_seen_at,
                'last_seen' => (string) $row->last_seen_at,
                'occurrences' => (int) $row->occurrences_count,
                'in_range' => (int) $row->in_range,
            ], $rows);
        });
    }

    /**
     * One issue of the environment: its row, occurrences per bucket over the scope,
     * its latest occurrences with the newest stack trace, and its activity.
     * Null data when the environment has no such issue.
     *
     * @return ReadOutcome holding array{
     *                     issue: array{id: int, type: string, subtype: ?string, status: string, class: string, message: string, first_seen: string, last_seen: string, occurrences: int, fingerprint: string},
     *                     series: array<string, array{call_count: int}>,
     *                     occurrences: list<array{at: string, trace: ?string, file: ?string, server: ?string, handled: bool}>,
     *                     stack_trace: ?string,
     *                     activity: list<array{at: string, who: string, action: string, from: ?string, to: ?string}>
     *                     }|null
     */
    public function issue(ApmScope $scope, int $id): ReadOutcome
    {
        return $this->nightOwl->read(function (ConnectionInterface $db) use ($scope, $id): ?array {
            $issue = Rollups::row($db->selectOne('SELECT * FROM nightowl_issues WHERE id = ? AND environment = ?', [$id, $scope->environment]));

            if ($issue === null) {
                return null;
            }

            $fingerprint = (string) $issue->group_hash;
            $occurrences = $this->occurrences($db, $scope->environment, $fingerprint);

            return [
                'issue' => [
                    'id' => (int) $issue->id,
                    'type' => (string) $issue->type,
                    'subtype' => $issue->subtype,
                    'status' => (string) $issue->status,
                    'class' => (string) $issue->exception_class,
                    'message' => (string) $issue->exception_message,
                    'first_seen' => (string) $issue->first_seen_at,
                    'last_seen' => (string) $issue->last_seen_at,
                    'occurrences' => (int) $issue->occurrences_count,
                    'fingerprint' => $fingerprint,
                ],
                'series' => Rollups::series($db, $scope, 'exception', ['call_count'], filters: ['fingerprint' => $fingerprint]),
                'occurrences' => array_map(fn (array $row): array => array_diff_key($row, ['trace_ref' => true]), $occurrences),
                'stack_trace' => $this->stackTrace($db, $occurrences[0]['trace_ref'] ?? null),
                'activity' => $this->activity($db, $id),
            ];
        });
    }

    /**
     * @return list<array{at: string, trace: ?string, file: ?string, server: ?string, handled: bool, trace_ref: ?int}>
     */
    private function occurrences(ConnectionInterface $db, string $environment, string $fingerprint): array
    {
        if (preg_match('/^[0-9a-f]+$/', $fingerprint) !== 1) {
            return [];
        }

        $rows = Rollups::rows($db->select(
            'SELECT v.created_at, COALESCE(v.trace_id, v.execution_id)::text AS trace, v.file, v.line, v.handled, v.trace_ref, s.value AS server'
            .' FROM nightowl_exceptions_v2 v LEFT JOIN nightowl_dict_string s ON s.id = v.server_id'
            .' WHERE v.fingerprint = decode(?, \'hex\')'
            ." AND v.environment_id = (SELECT id FROM nightowl_dict_string WHERE kind = 'environment' AND value = ?)"
            .' ORDER BY v.created_at DESC LIMIT '.self::OCCURRENCES,
            [$fingerprint, $environment],
        ));

        return array_map(fn (stdClass $row): array => [
            'at' => (string) $row->created_at,
            'trace' => $row->trace,
            'file' => $row->file === null ? null : $row->file.':'.$row->line,
            'server' => $row->server,
            'handled' => (bool) $row->handled,
            'trace_ref' => $row->trace_ref === null ? null : (int) $row->trace_ref,
        ], $rows);
    }

    /** The stack trace text the agent stored deflated in nightowl_dict_trace. */
    private function stackTrace(ConnectionInterface $db, ?int $traceRef): ?string
    {
        if ($traceRef === null) {
            return null;
        }

        $deflated = Rollups::row($db->selectOne('SELECT trace_z FROM nightowl_dict_trace WHERE id = ?', [$traceRef]))?->trace_z;

        if (is_resource($deflated)) {
            $deflated = stream_get_contents($deflated);
        }

        if (! is_string($deflated) || $deflated === '') {
            return null;
        }

        $trace = @gzinflate($deflated);

        return $trace === false ? null : $trace;
    }

    /**
     * @return list<array{at: string, who: string, action: string, from: ?string, to: ?string}>
     */
    private function activity(ConnectionInterface $db, int $id): array
    {
        $rows = Rollups::rows($db->select(
            'SELECT created_at, actor_type, user_name, action, old_value, new_value FROM nightowl_issue_activity WHERE issue_id = ? ORDER BY created_at DESC, id DESC LIMIT 50',
            [$id],
        ));

        return array_map(fn (stdClass $row): array => [
            'at' => (string) $row->created_at,
            'who' => $row->actor_type === 'agent' ? 'NightOwl agent' : (string) ($row->user_name ?? $row->actor_type),
            'action' => (string) $row->action,
            'from' => $row->old_value,
            'to' => $row->new_value,
        ], $rows);
    }
}
