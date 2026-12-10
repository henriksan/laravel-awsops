<?php

declare(strict_types=1);

namespace LaravelAwsOps\Actions;

use Closure;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppOperations;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Ecs\EcsInventory;
use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ServiceScaling;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Support\ReadOutcome;
use LogicException;
use Throwable;

/**
 * The Nodes page's writes, on the hosting app (ops.aws.hosting_app) only,
 * guarded and audited. Nothing here takes an app id: the target is always
 * the hosting app, whichever app the page shows.
 *
 * Each write needs Operate, a configured hosting app, a service of that
 * app that is not the one the console runs on (self_service) and a step-up
 * from the last five minutes, then the target checks (read from AWS just
 * before writing). It leaves an audit row: Refused when a guard said no
 * (nothing sent to AWS), otherwise Pending before the call, settled to
 * Succeeded or Failed after it. The AWS calls are AwsAppOperations'.
 */
final class NodeActions
{
    public const string SelfRefusal = 'The console runs on this service: stopping or restarting it from here would end the request doing it. Use the AWS console or CLI.';

    public const string NoHostingApp = 'No hosting app is configured (ops.aws.hosting_app).';

    public function __construct(
        private readonly AwsResolver $resolver,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
        private readonly Operators $operators,
    ) {}

    /**
     * Stops one running task of a hosting-app service (StopTask, with the
     * operator in the reason). The task must belong to that service now.
     */
    public function stopServiceTask(string $serviceKey, string $taskId): ActionResult
    {
        $name = $this->serviceName($serviceKey);

        return $this->perform(AuditAction::EcsStopTask, $name.'/'.$taskId, ['service' => $name, 'task' => $taskId], $serviceKey,
            check: function () use ($name, $taskId): ?string {
                if (preg_match('/^[a-f0-9]{32}$/', $taskId) !== 1) {
                    return 'A task id is 32 hex characters.';
                }

                $tasks = $this->inventory()->taskIds($name);

                if (! $tasks->isOk()) {
                    return (string) $tasks->message;
                }

                return in_array($taskId, (array) $tasks->data, true) ? null : "Task {$taskId} is not running in {$name} (any more).";
            },
            write: fn (AwsAppOperations $operations): ReadOutcome => $operations->stopServiceTask($name, $taskId, 'Stopped from the ops console by '.($this->operators->displayName() ?? 'unknown')),
            done: "Stopping task {$taskId}. The service starts a replacement.",
        );
    }

    /**
     * A rolling restart (UpdateService, forceNewDeployment).
     */
    public function restartService(string $serviceKey): ActionResult
    {
        $name = $this->serviceName($serviceKey);

        return $this->perform(AuditAction::EcsRestartService, $name, ['service' => $name], $serviceKey,
            check: fn (): ?string => null,
            write: fn (AwsAppOperations $operations): ReadOutcome => $operations->forceNewDeployment($name),
            done: "Restarting {$name}: ECS replaces its tasks one by one.",
        );
    }

    /**
     * The service's task count now (UpdateService desiredCount), within its
     * scalable target's min and max.
     */
    public function setDesiredCount(string $serviceKey, int $desired): ActionResult
    {
        $name = $this->serviceName($serviceKey);
        $target = null;

        return $this->perform(AuditAction::EcsSetDesiredCount, $name, ['service' => $name, 'desired' => $desired], $serviceKey,
            check: function () use ($name, $desired, &$target): ?string {
                $refusal = $this->readTarget($name, $target);

                return match (true) {
                    $refusal !== null || $target === null => $refusal,
                    $desired < $target->min || $desired > $target->max => "The desired count must be between {$target->min} and {$target->max} (the autoscaling min and max).",
                    default => null,
                };
            },
            write: fn (AwsAppOperations $operations): ReadOutcome => $operations->setDesiredCount($name, $desired),
            done: "{$name} now runs {$desired} tasks (until autoscaling changes it).",
        );
    }

    /**
     * New min and max of the service's scalable target
     * (RegisterScalableTarget), ScalableTarget::LowestMin ≤ min ≤ max ≤
     * ScalableTarget::HighestMax.
     */
    public function setCapacity(string $serviceKey, int $min, int $max): ActionResult
    {
        $name = $this->serviceName($serviceKey);
        $target = null;

        return $this->perform(AuditAction::AutoscalingSetCapacity, $name, ['service' => $name, 'min' => $min, 'max' => $max], $serviceKey,
            check: function () use ($name, $min, $max, &$target): ?string {
                if ($min < ScalableTarget::LowestMin || $max > ScalableTarget::HighestMax || $min > $max) {
                    return 'Min and max must satisfy '.ScalableTarget::LowestMin.' ≤ min ≤ max ≤ '.ScalableTarget::HighestMax.'.';
                }

                return $this->readTarget($name, $target);
            },
            write: function (AwsAppOperations $operations) use ($min, $max, &$target): ReadOutcome {
                return $operations->setCapacity($this->target($target), $min, $max);
            },
            done: "{$name} now scales between {$min} and {$max} tasks.",
        );
    }

    /**
     * A new target value for one target tracking policy (PutScalingPolicy,
     * every other field as read from AWS just before).
     */
    public function setPolicyTarget(string $serviceKey, string $policyName, float $targetValue): ActionResult
    {
        $name = $this->serviceName($serviceKey);
        $target = null;

        return $this->perform(AuditAction::AutoscalingSetPolicyTarget, $name.' '.$policyName, ['service' => $name, 'policy' => $policyName, 'target_value' => $targetValue], $serviceKey,
            check: function () use ($name, $policyName, $targetValue, &$target): ?string {
                if (! is_finite($targetValue) || $targetValue <= 0) {
                    return 'The target value must be above 0.';
                }

                $refusal = $this->readTarget($name, $target);
                $policy = $target?->policy($policyName);

                return match (true) {
                    $refusal !== null => $refusal,
                    $policy === null => "{$name} has no scaling policy {$policyName}.",
                    ! $policy->isTargetTracking() => "{$policyName} is not a target tracking policy.",
                    default => null,
                };
            },
            write: function (AwsAppOperations $operations) use ($policyName, $targetValue, &$target): ReadOutcome {
                $scalable = $this->target($target);

                return $operations->setPolicyTargetValue($scalable, $scalable->policy($policyName) ?? throw new LogicException('Policy gone.'), $targetValue);
            },
            done: "{$policyName} now tracks {$targetValue}.",
        );
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  Closure(): ?string  $check  a refusal, or null; runs after the guards, before the write
     * @param  Closure(AwsAppOperations): ReadOutcome  $write
     */
    private function perform(AuditAction $action, string $target, array $details, string $serviceKey, Closure $check, Closure $write, string $done): ActionResult
    {
        $operator = $this->operators->current();
        $canOperate = ConsolePermission::Operate->grantedTo($operator);
        // Resolved only for an operator who may write at all.
        $operations = $canOperate ? $this->resolver->hostingOperations() : null;
        $app = $operations?->app;

        $refusal = match (true) {
            ! $canOperate => 'This needs the '.(ConsolePermission::Operate->ability() ?? 'operate').' permission.',
            $app === null => self::NoHostingApp,
            ! array_key_exists($serviceKey, $app->services) => "Unknown service {$serviceKey}.",
            EcsInventory::isSelf($app, $serviceKey) => self::SelfRefusal,
            default => null,
        };

        if ($refusal === null) {
            try {
                $this->stepUp->ensure($operator);
            } catch (StepUpRequired $exception) {
                $refusal = $exception->getMessage();
            }
        }

        $refusal ??= $check();

        if ($refusal !== null || $operations === null) {
            $refusal ??= self::NoHostingApp;
            $this->audit->record($action, $target, [...$details, 'refusal' => $refusal], AuditStatus::Refused, stepUpMethod: $this->stepUp->method($operator));

            return ActionResult::refused($refusal);
        }

        $entry = $this->audit->record($action, $target, $details, AuditStatus::Pending, stepUpMethod: $this->stepUp->method($operator));

        try {
            $outcome = $write($operations);
        } catch (Throwable $exception) {
            report($exception);
            $this->audit->settle($entry, AuditStatus::Failed);

            return ActionResult::failed('The call failed unexpectedly: '.class_basename($exception).'.');
        }

        $this->audit->settle($entry, $outcome->isOk() ? AuditStatus::Succeeded : AuditStatus::Failed);

        return $outcome->isOk() ? ActionResult::succeeded($done) : ActionResult::failed((string) $outcome->message);
    }

    /** The hosting app, or null when none is configured. */
    private function hostingApp(): ?AwsApp
    {
        return $this->resolver->hostingClients()?->app;
    }

    private function serviceName(string $serviceKey): string
    {
        return $this->hostingApp()?->services[$serviceKey]['service'] ?? $serviceKey;
    }

    private function inventory(): EcsInventory
    {
        return new EcsInventory($this->resolver->hostingClients() ?? throw new LogicException('No hosting app.'));
    }

    /**
     * Reads the service's scalable target now into $target.
     *
     * @return string|null a refusal: the read failed, or there is no target
     */
    private function readTarget(string $serviceName, ?ScalableTarget &$target): ?string
    {
        $clients = $this->resolver->hostingClients();

        if ($clients === null) {
            return self::NoHostingApp;
        }

        $outcome = (new ServiceScaling($clients))->forService($serviceName);

        if (! $outcome->isOk()) {
            return (string) $outcome->message;
        }

        $target = $outcome->data instanceof ScalableTarget ? $outcome->data : null;

        return $target === null ? "{$serviceName} has no autoscaling target." : null;
    }

    private function target(?ScalableTarget $target): ScalableTarget
    {
        return $target ?? throw new LogicException('The scalable target was not read.');
    }
}
