<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * With ops.agent.allowed_ips set, only those IPs or CIDRs reach the agent;
 * everyone else gets the same 404 as with the role off. A list of only
 * invalid entries matches nothing, so it refuses everything.
 */
final class RestrictAgentNetwork
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowed = config('ops.agent.allowed_ips');
        $list = array_values(array_filter(
            is_array($allowed) ? $allowed : [],
            static fn (mixed $entry): bool => is_string($entry) && trim($entry) !== '',
        ));

        if ($list !== [] && ! IpUtils::checkIp((string) $request->ip(), array_map(trim(...), $list))) {
            abort(404);
        }

        return $next($request);
    }
}
