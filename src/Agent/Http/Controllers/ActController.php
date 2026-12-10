<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\AppActs;

/**
 * The agent's act endpoints: each delegates to AppActs with the verified
 * AgentCall, which audits it on this app and requires the console's signed
 * step-up claim.
 *
 * Bodies are decoded from the raw, digest-verified request content, never
 * from input(), which global middleware may have trimmed.
 *
 * The router keeps controller instances, so AppActs is resolved per call.
 */
final class ActController
{
    /** Keys the agent itself uses; see AppActs::ReservedCachePrefix. */
    public const string ReservedCachePrefix = AppActs::ReservedCachePrefix;

    public const int MaxCacheKeyLength = AppActs::MaxCacheKeyLength;

    public function retryFailedJob(Request $request, string $id): JsonResponse
    {
        $call = AgentCall::of($request);

        return $call === null
            ? AgentResponse::unauthorized()
            : AgentResponse::act(app(AppActs::class)->retryFailedJob($id, $call));
    }

    public function forgetFailedJob(Request $request, string $id): JsonResponse
    {
        $call = AgentCall::of($request);

        return $call === null
            ? AgentResponse::unauthorized()
            : AgentResponse::act(app(AppActs::class)->forgetFailedJob($id, $call));
    }

    public function forgetCacheKey(Request $request): JsonResponse
    {
        $call = AgentCall::of($request);

        return $call === null
            ? AgentResponse::unauthorized()
            : AgentResponse::act(app(AppActs::class)->forgetCacheKey(self::body($request)['key'] ?? null, $call));
    }

    public function runArtisan(Request $request): JsonResponse
    {
        $call = AgentCall::of($request);

        return $call === null
            ? AgentResponse::unauthorized()
            : AgentResponse::act(app(AppActs::class)->runArtisan(self::body($request)['command'] ?? null, $call));
    }

    public function showArtisanRun(Request $request, string $run): JsonResponse
    {
        $call = AgentCall::of($request);

        return $call === null
            ? AgentResponse::unauthorized()
            : AgentResponse::act(app(AppActs::class)->showArtisanRun($run, $call));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function body(Request $request): array
    {
        $decoded = json_decode($request->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
