<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Security\StepUp;
use Symfony\Component\HttpFoundation\Response;

/**
 * Horizon's dashboard reads with the View permission. Its writes (retry a
 * job or a batch, start or stop monitoring a tag) need Operate and a
 * step-up from the last five minutes, taken on the Queues page. Every
 * write, done or refused, is audited.
 */
class GuardHorizonWrites
{
    public function __construct(
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $user = $request->user();
        $target = $request->method().' '.$request->path();

        $refusal = match (true) {
            $user === null || ! ConsolePermission::Operate->grantedTo($user) => 'Horizon actions need the operate permission.',
            ! $this->stepUp->isFresh($user) => 'Unlock Horizon actions on the Queues page first (step-up, five minutes).',
            default => null,
        };

        if ($refusal !== null) {
            $this->audit->record(AuditAction::HorizonAction, $target, status: AuditStatus::Refused);

            return response()->json(['message' => $refusal], 403);
        }

        $response = $next($request);

        $this->audit->record(
            AuditAction::HorizonAction,
            $target,
            ['response_status' => $response->getStatusCode()],
            $response->isSuccessful() ? AuditStatus::Ok : AuditStatus::Failed,
            stepUpMethod: $this->stepUp->method($user),
        );

        return $response;
    }
}
