<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Security\Passkeys;
use LaravelAwsOps\Security\StepUp;

/**
 * "Confirm with passkey" for a step-up: a fresh passkey assertion from the
 * signed-in operator, who has already passed the MFA challenge. Failures
 * count against the same budget as the challenge.
 */
final class StepUpPasskeyController
{
    public function __construct(
        private readonly Operators $operators,
        private readonly Passkeys $passkeys,
        private readonly StepUp $stepUp,
    ) {}

    public function options(): JsonResponse
    {
        $operator = $this->operators->current();
        $verifier = $this->passkeys->verifier();

        if ($operator === null || $verifier === null || ! $this->passkeys->offeredTo($operator)) {
            return response()->json(['message' => 'No passkey is registered for this account.'], 404);
        }

        return response()->json($verifier->issue($operator, StepUp::PasskeyPurpose));
    }

    public function confirm(Request $request): JsonResponse
    {
        $operator = $this->operators->current();

        if ($operator === null || ! $this->passkeys->offeredTo($operator)) {
            return response()->json(['message' => 'No passkey is registered for this account.'], 404);
        }

        $payload = MfaChallengeController::validatedAssertion($request);
        $throttleKey = MfaChallengeController::throttleKey($operator);

        if (RateLimiter::tooManyAttempts($throttleKey, MfaChallengeController::MaxAttempts)) {
            return response()->json(['message' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.'], 429);
        }

        if (! $this->stepUp->confirmWithPasskey($operator, $payload)) {
            RateLimiter::hit($throttleKey, 60);

            return response()->json(['message' => 'The passkey could not be verified.'], 401);
        }

        RateLimiter::clear($throttleKey);

        return response()->json(['result' => 'ok']);
    }
}
