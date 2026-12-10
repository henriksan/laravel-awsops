<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use Closure;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Fleet\FleetWrites;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use Throwable;

/**
 * The guard around every console act on an app: the permission, then the
 * act's own check, then a step-up from the last five minutes. A refusal
 * is audited Refused and nothing is called. Otherwise a Pending row is
 * written first and the act runs with an OperatorAct (operator, step-up
 * and that row), which a remote app receives signed and audits on its
 * side; the row is then settled by the result, unless the act settles it
 * later (a queued artisan run).
 */
final class AppWrites
{
    public function __construct(
        private readonly Operators $operators,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
        private readonly FleetWrites $fleetWrites,
    ) {}

    /**
     * @param  array<string, mixed>  $details  never a value or a secret
     * @param  Closure(OperatorAct): ActResult  $act
     * @param  (Closure(): ?string)|null  $check  a refusal, or null; runs before the step-up check
     */
    public function perform(AppConnection $connection, AuditAction $action, ConsolePermission $permission, ?string $target, array $details, Closure $act, ?Closure $check = null): ActResult
    {
        $operator = $this->operators->current();
        $details = [...$details, 'app' => $connection->key()];

        $refusal = $permission->grantedTo($operator)
            ? ($check === null ? null : $check())
            : 'This needs the '.($permission->ability() ?? $permission->value).' permission.';

        if ($refusal === null) {
            try {
                $this->stepUp->ensure($operator);
            } catch (StepUpRequired $exception) {
                $refusal = $exception->getMessage();
            }
        }

        $method = $this->stepUp->method($operator);
        $at = $this->stepUp->confirmedAt($operator);

        if ($refusal === null && $at === null) {
            $refusal = (new StepUpRequired)->getMessage();
        }

        if ($refusal !== null) {
            $this->audit->record($action, $target, [...$details, 'reason' => $refusal], AuditStatus::Refused, stepUpMethod: $method);

            return ActResult::refused($refusal);
        }

        $entry = $this->audit->record($action, $target, $details, AuditStatus::Pending, stepUpMethod: $method);
        $identifier = $operator?->getAuthIdentifier();

        $operatorAct = new OperatorAct(
            is_scalar($identifier) ? (string) $identifier : null,
            $this->fleetWrites->operatorName(),
            $method ?? 'unknown',
            (int) $at,
            (int) $entry->id,
        );

        try {
            $result = $act($operatorAct);
        } catch (Throwable $exception) {
            report($exception);
            $this->audit->settle($entry, AuditStatus::Failed);

            return ActResult::failed('The call failed unexpectedly: '.class_basename($exception).'.');
        }

        if (! $result->settledLater) {
            $this->audit->settle($entry, match ($result->state) {
                ActResult::Succeeded => AuditStatus::Succeeded,
                ActResult::Refused => AuditStatus::Refused,
                default => AuditStatus::Failed,
            });
        }

        return $result;
    }
}
