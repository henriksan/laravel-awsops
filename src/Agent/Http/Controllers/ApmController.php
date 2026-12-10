<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\ApmRequestRefused;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Agent\AppApm;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The agent's APM endpoints. The reads, under scope `apm`, each answer
 * with the AppApm outcome for this app's own NightOwl data; input that
 * AppApm refuses is answered 422 refused with a fixed message. The one act,
 * an issue's status under scope `act:apm`, delegates to AppActs, which
 * needs the console's step-up claim and audits it here; its body is
 * decoded from the raw, digest-verified content, never from input(). The
 * input is never echoed.
 *
 * The query is parsed from the raw, signature-covered QUERY_STRING, never
 * from $request->query(), which global middleware may have trimmed or
 * nulled.
 *
 * The router keeps controller instances, so AppApm and AppActs are resolved
 * per call.
 */
final class ApmController
{
    public function context(Request $request): JsonResponse
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->context(self::query($request), $call));
    }

    public function overview(Request $request): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->overview(self::query($request)));
    }

    public function requests(Request $request): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->requests(self::query($request)));
    }

    public function route(Request $request, string $hash): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->route($hash, self::query($request)));
    }

    public function issues(Request $request): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->issues(self::query($request)));
    }

    public function issue(Request $request, string $id): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->issue($id, self::query($request)));
    }

    public function timeline(Request $request, string $trace): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->timeline($trace, self::query($request)));
    }

    public function breakdown(Request $request): JsonResponse
    {
        return $this->answer(static fn (AppApm $apm): ReadOutcome => $apm->breakdown(self::query($request)));
    }

    public function setIssueStatus(Request $request, string $id): JsonResponse
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        $decoded = json_decode($request->getContent(), true);
        $body = is_array($decoded) ? $decoded : [];

        return AgentResponse::act(app(AppActs::class)->setIssueStatus($id, $body['environment'] ?? null, $body['status'] ?? null, $call));
    }

    /**
     * @param  Closure(AppApm): ReadOutcome  $read
     */
    private function answer(Closure $read): JsonResponse
    {
        try {
            return AgentResponse::outcome($read(app(AppApm::class)));
        } catch (ApmRequestRefused $e) {
            return AgentResponse::refused($e->getMessage(), 422);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function query(Request $request): array
    {
        $query = [];
        parse_str((string) $request->server->get('QUERY_STRING', ''), $query);

        return $query;
    }
}
