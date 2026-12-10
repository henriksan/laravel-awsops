<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the key-management routes (pairing/rotate, retire, unpair) in
 * place of a scope: only a key paired with a one-time code may use them,
 * and each only manages the calling key itself. A key from
 * ops.agent.consoles can only be changed in config; the refusal is audited.
 */
final class RequirePairedKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        if (! $call->console->paired) {
            app(AuditLog::class)->recordAgentCall(
                AuditAction::AgentRefused,
                $call->console->keyId,
                $call->operator,
                'pairing',
                mb_substr($request->path(), 0, 255),
                ['reason' => 'not a paired key'],
                AuditStatus::Refused,
            );

            return AgentResponse::refused('This console key is set in ops.agent.consoles; it can only be changed there.', 403);
        }

        return $next($request);
    }
}
