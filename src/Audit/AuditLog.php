<?php

declare(strict_types=1);

namespace LaravelAwsOps\Audit;

use Illuminate\Contracts\Auth\Authenticatable;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Models\AuditEntry;

/**
 * Writes the console's append-only audit rows: who (through Operators), what,
 * on which target and from where.
 */
final class AuditLog
{
    private const int MaxLength = 255;

    public function __construct(private readonly Operators $operators) {}

    /**
     * @param  array<string, mixed>  $details  never values or secrets: filters, ranges, counts
     */
    public function record(
        AuditAction $action,
        ?string $target = null,
        array $details = [],
        AuditStatus $status = AuditStatus::Ok,
        ?Authenticatable $operator = null,
        ?string $stepUpMethod = null,
    ): AuditEntry {
        $operator ??= $this->operators->current();
        $identifier = $operator?->getAuthIdentifier();
        $name = $operator === null ? null : $this->operators->displayName($operator);
        $request = request();

        return AuditEntry::query()->create([
            'user_id' => $identifier === null ? null : (string) $identifier,
            'user_email' => $name === null ? null : self::cut($name),
            'action' => $action->value,
            'target' => $target === null ? null : self::cut($target),
            'details' => $details === [] ? null : $details,
            'status' => $status->value,
            'step_up_method' => $stepUpMethod,
            'ip' => $request->ip() ?? '',
            'user_agent' => self::cut((string) $request->userAgent()),
        ]);
    }

    /**
     * An agent call, recorded on the agent: the console key stands in for
     * the user (agent:<first 32 hex of its id>) and the operator named in
     * the signed request for the name. Operators is never consulted.
     *
     * @param  array<string, mixed>  $details  never values or secrets
     */
    public function recordAgentCall(
        AuditAction $action,
        string $consoleKeyId,
        ?string $operator,
        string $scope,
        ?string $target = null,
        array $details = [],
        AuditStatus $status = AuditStatus::Ok,
        ?string $stepUpMethod = null,
        ?int $stepUpAt = null,
    ): AuditEntry {
        $request = request();

        if ($stepUpAt !== null) {
            $details['step_up_at'] = $stepUpAt;
        }

        return AuditEntry::query()->create([
            'user_id' => 'agent:'.substr($consoleKeyId, 0, 32),
            'user_email' => $operator === null ? null : self::cut($operator),
            'action' => $action->value,
            'target' => $target === null ? null : self::cut($target),
            'details' => [...$details, 'console_key' => $consoleKeyId, 'scope' => $scope, 'via' => 'agent'],
            'status' => $status->value,
            'step_up_method' => $stepUpMethod,
            'ip' => $request->ip() ?? '',
            'user_agent' => self::cut((string) $request->userAgent()),
        ]);
    }

    /** Settles a pending write: only status and finished_at change. */
    public function settle(AuditEntry $entry, AuditStatus $status): AuditEntry
    {
        $entry->status = $status->value;
        $entry->finished_at = now();
        $entry->save();

        return $entry;
    }

    private static function cut(string $value): string
    {
        return mb_substr($value, 0, self::MaxLength);
    }
}
