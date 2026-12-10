<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Http\JsonResponse;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;

/**
 * The agent's JSON answers. Every one is marked no-store.
 */
final class AgentResponse
{
    public static function outcome(ReadOutcome $outcome): JsonResponse
    {
        return match ($outcome->state) {
            ReadState::Ok => self::ok(is_array($outcome->data) ? $outcome->data : ['value' => $outcome->data]),
            ReadState::NotPermitted => self::json(['state' => 'not_permitted', 'message' => (string) $outcome->message], 200),
            default => self::json(['state' => 'unavailable', 'message' => (string) $outcome->message], 200),
        };
    }

    public static function act(ActOutcome $outcome): JsonResponse
    {
        return self::json($outcome->body(), $outcome->status);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function ok(array $data, int $status = 200): JsonResponse
    {
        return self::json(['state' => 'ok', 'data' => $data], $status);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function refused(string $message, int $status, array $data = []): JsonResponse
    {
        return self::json([
            'state' => 'refused',
            'message' => $message,
            ...($data === [] ? [] : ['data' => $data]),
        ], $status);
    }

    public static function failed(string $message, int $status = 409): JsonResponse
    {
        return self::json(['state' => 'failed', 'message' => $message], $status);
    }

    public static function unauthorized(): JsonResponse
    {
        return self::json(['error' => 'unauthorized'], 401);
    }

    public static function notReady(): JsonResponse
    {
        return self::json(['error' => 'not_ready', 'message' => 'This app has no signing key: run php artisan ops:keys.'], 503);
    }

    public static function unavailable(): JsonResponse
    {
        return self::json(['error' => 'unavailable'], 503);
    }

    public static function serverError(): JsonResponse
    {
        return self::json(['error' => 'server_error'], 500);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function json(array $body, int $status): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
