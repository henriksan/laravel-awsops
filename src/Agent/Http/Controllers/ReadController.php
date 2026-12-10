<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\AppReads;

/**
 * The agent's read endpoints: each answers with the AppReads outcome.
 * AppReads is resolved per call, since the router keeps controller instances.
 */
final class ReadController
{
    public function health(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->health());
    }

    public function queues(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->queues());
    }

    public function cache(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->cache());
    }

    public function database(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->database());
    }

    public function schedule(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->schedule());
    }

    public function horizon(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->horizon());
    }

    public function app(): JsonResponse
    {
        return AgentResponse::outcome(app(AppReads::class)->about());
    }
}
