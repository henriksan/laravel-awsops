<?php

declare(strict_types=1);

namespace LaravelAwsOps\GitHub;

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
 * Switches the infra mode by starting the configured workflow with input
 * mode (it records the mode on the ref, applies Terraform and rolls the
 * services). Guarded and audited like the Nodes actions: Operate, GitHub
 * configured with a token, a fresh step-up, a mode that exists and is not
 * the current one (both read from GitHub just before). Refused when a
 * guard said no (nothing sent), otherwise Pending before the dispatch and
 * Succeeded or Failed after it. No audit row ever holds the token.
 */
final class InfraModeSwitch
{
    public function __construct(
        private readonly InfraModeClient $github,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
        private readonly Operators $operators,
    ) {}

    public function canOperate(?Authenticatable $operator = null): bool
    {
        return ConsolePermission::Operate->grantedTo($operator ?? $this->operators->current());
    }

    public static function operateRefusal(): string
    {
        return 'Switching the infra mode needs the '.(ConsolePermission::Operate->ability() ?? 'operate').' permission.';
    }

    public function switchTo(string $mode): ActionResult
    {
        $operator = $this->operators->current();
        $details = ['mode' => $mode];

        $refusal = match (true) {
            $operator === null || ! $this->canOperate($operator) => self::operateRefusal(),
            default => $this->github->unavailableReason(),
        };

        if ($refusal === null) {
            try {
                $this->stepUp->ensure($operator);
            } catch (StepUpRequired $exception) {
                $refusal = $exception->getMessage();
            }
        }

        if ($refusal === null) {
            $modes = $this->github->modes(fresh: true);
            $current = $this->github->currentMode(fresh: true);
            $from = $current->isOk() && $current->data instanceof CurrentMode ? $current->data->mode : null;
            $details['from'] = $from;

            $refusal = match (true) {
                ! $modes->isOk() => (string) $modes->message,
                ! $modes->data instanceof InfraModes => 'The mode definitions ('.$this->github->modesPath().') are not on '.$this->github->ref().' yet.',
                ! $modes->data->has($mode) => "There is no infra mode {$mode}.",
                ! $current->isOk() => (string) $current->message,
                $from === $mode => "{$mode} is the current mode already.",
                default => null,
            };
        }

        if ($refusal !== null) {
            $this->audit->record(AuditAction::InfraModeSwitch, $mode, [...$details, 'refusal' => $refusal], AuditStatus::Refused, $operator);

            return ActionResult::refused($refusal);
        }

        $entry = $this->audit->record(AuditAction::InfraModeSwitch, $mode, $details, AuditStatus::Pending, $operator, $this->stepUp->method($operator));

        try {
            $outcome = $this->github->dispatch($mode);
        } catch (Throwable $exception) {
            report($exception);
            $this->audit->settle($entry, AuditStatus::Failed);

            return ActionResult::failed('The dispatch failed unexpectedly: '.class_basename($exception).'.');
        }

        $this->audit->settle($entry, $outcome->isOk() ? AuditStatus::Succeeded : AuditStatus::Failed);

        return $outcome->isOk()
            ? ActionResult::succeeded("Started the infra workflow with mode {$mode}. It records the mode on {$this->github->ref()}, applies Terraform and rolls the services; follow it under Workflow runs.")
            : ActionResult::failed((string) $outcome->message);
    }
}
