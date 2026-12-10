<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every agent route names one scope. The verified call must hold it
 * (granted to the key and within the agent's cap); refused act calls are
 * audited, refused reads are not.
 */
final class RequireScope
{
    public static function for(Scope $scope): string
    {
        return self::class.':'.$scope->value;
    }

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        $wanted = Scope::tryFrom($scope);

        if ($wanted === null) {
            return AgentResponse::refused('This route names an unknown scope.', 403);
        }

        if (! $call->allows($wanted)) {
            if ($wanted->isAct()) {
                app(AuditLog::class)->recordAgentCall(
                    AuditAction::AgentRefused,
                    $call->console->keyId,
                    $call->operator,
                    $wanted->value,
                    mb_substr($request->path(), 0, 255),
                    ['reason' => 'scope not granted'],
                    AuditStatus::Refused,
                );
            }

            return AgentResponse::refused("This console key may not use {$wanted->value} on this app.", 403);
        }

        return $next($request);
    }
}
