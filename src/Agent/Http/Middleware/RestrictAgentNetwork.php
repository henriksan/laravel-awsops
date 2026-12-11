<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * With ops.agent.allowed_ips set, only those IPs or CIDRs reach the agent;
 * everyone else gets a bare 404. A list of only invalid entries matches
 * nothing, so it refuses everything.
 *
 * The 404 is answered here, not thrown: a thrown abort(404) is rendered by
 * the app's handler, and with APP_DEBUG on that body carries a stack trace
 * with the app's paths.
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
            return new Response(Response::$statusTexts[Response::HTTP_NOT_FOUND], Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return $next($request);
    }
}
