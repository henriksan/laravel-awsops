<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use Throwable;

/**
 * The guard around every fleet registry write: the Fleet permission, then
 * the write's own checks, then a step-up from the last five minutes. A
 * refusal is audited Refused and nothing is sent; otherwise a Pending row
 * is written first and settled to Succeeded or Failed after the write.
 */
final class FleetWrites
{
    public function __construct(
        private readonly Operators $operators,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
    ) {}

    public function canManage(?Authenticatable $operator = null): bool
    {
        return ConsolePermission::Fleet->grantedTo($operator);
    }

    /** Who to name to an app as the operator of a call. */
    public function operatorName(): string
    {
        $operator = $this->operators->current();

        if ($operator === null) {
            return 'operator';
        }

        $name = $this->operators->displayName($operator);

        if (is_string($name) && $name !== '') {
            return $name;
        }

        $id = $operator->getAuthIdentifier();

        return is_scalar($id) && (string) $id !== '' ? 'operator '.$id : 'operator';
    }

    /**
     * @param  array<string, mixed>  $details  never a secret or a pairing code
     * @param  Closure(): ?string  $check  a refusal, or null; runs before the step-up check
     * @param  Closure(): ActionResult  $write
     */
    public function perform(AuditAction $action, string $target, array $details, Closure $check, Closure $write): ActionResult
    {
        $operator = $this->operators->current();

        $refusal = $this->canManage($operator)
            ? $check()
            : 'This needs the '.(ConsolePermission::Fleet->ability() ?? 'fleet').' permission.';

        if ($refusal === null) {
            try {
                $this->stepUp->ensure($operator);
            } catch (StepUpRequired $exception) {
                $refusal = $exception->getMessage();
            }
        }

        if ($refusal !== null) {
            $this->audit->record($action, $target, [...$details, 'refusal' => $refusal], AuditStatus::Refused, stepUpMethod: $this->stepUp->method($operator));

            return ActionResult::refused($refusal);
        }

        $entry = $this->audit->record($action, $target, $details, AuditStatus::Pending, stepUpMethod: $this->stepUp->method($operator));

        try {
            $result = $write();
        } catch (Throwable $exception) {
            report($exception);
            $this->audit->settle($entry, AuditStatus::Failed);

            return ActionResult::failed('The call failed unexpectedly: '.class_basename($exception).'.');
        }

        $this->audit->settle($entry, $result->isSucceeded() ? AuditStatus::Succeeded : AuditStatus::Failed);

        return $result;
    }
}
