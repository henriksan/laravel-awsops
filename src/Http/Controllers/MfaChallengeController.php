<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Security\OperatorMfa;
use LaravelAwsOps\Security\Passkeys;
use LaravelAwsOps\Security\StepUp;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second-factor prompt in front of the console: a TOTP code or a
 * passkey. Either opens the console for the session and also counts as a
 * step-up for the next five minutes. Both share one attempt budget.
 */
final class MfaChallengeController
{
    /** Failed attempts (codes and passkeys together) allowed per operator per minute. */
    public const int MaxAttempts = 5;

    /** The PasskeyVerifier purpose of the challenge; never the step-up's. */
    public const string PasskeyPurpose = 'ops-mfa';

    public function __construct(
        private readonly Operators $operators,
        private readonly OperatorMfa $mfa,
        private readonly Passkeys $passkeys,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
    ) {}

    public static function throttleKey(Authenticatable $operator): string
    {
        return 'ops-mfa:'.(string) $operator->getAuthIdentifier();
    }

    public function show(): Response|RedirectResponse
    {
        $operator = $this->operators->current();

        if ($operator === null || ! $this->mfa->isEnrolled($operator)) {
            return $this->notEnrolled();
        }

        if ($this->mfa->isVerified($operator)) {
            return redirect()->to(ConsolePanelProvider::consoleUrl());
        }

        return response()->view('ops::mfa-challenge', [
            'enrolled' => true,
            'hasTotp' => $this->operators->hasTotp($operator),
            'hasPasskey' => $this->passkeys->offeredTo($operator),
        ]);
    }

    public function verify(Request $request): Response|RedirectResponse
    {
        $operator = $this->operators->current();

        if ($operator === null || ! $this->mfa->isEnrolled($operator)) {
            return $this->notEnrolled();
        }

        $request->validate(['code' => ['required', 'string', 'max:16']]);

        $throttleKey = self::throttleKey($operator);

        if (RateLimiter::tooManyAttempts($throttleKey, self::MaxAttempts)) {
            return back()->withErrors(['code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.']);
        }

        if (! $this->operators->verifyTotp((string) $request->input('code'), $operator)) {
            RateLimiter::hit($throttleKey, 60);
            $this->audit->record(AuditAction::MfaFailed, status: AuditStatus::Refused, operator: $operator, stepUpMethod: StepUp::MethodTotp);

            return back()->withErrors(['code' => 'That code is not valid.']);
        }

        $this->passed($request, $operator, StepUp::MethodTotp);

        return redirect()->intended(ConsolePanelProvider::consoleUrl());
    }

    /** Request options for the signed-in operator's own passkeys. */
    public function passkeyOptions(): JsonResponse
    {
        $operator = $this->operators->current();
        $verifier = $this->passkeys->verifier();

        if ($operator === null || $verifier === null || ! $this->passkeys->offeredTo($operator)) {
            return response()->json(['message' => 'No passkey is registered for this account.'], 404);
        }

        return response()->json($verifier->issue($operator, self::PasskeyPurpose));
    }

    public function verifyPasskey(Request $request): JsonResponse
    {
        $operator = $this->operators->current();
        $verifier = $this->passkeys->verifier();

        if ($operator === null || $verifier === null || ! $this->passkeys->offeredTo($operator)) {
            return response()->json(['message' => 'No passkey is registered for this account.'], 404);
        }

        $payload = self::validatedAssertion($request);
        $throttleKey = self::throttleKey($operator);

        if (RateLimiter::tooManyAttempts($throttleKey, self::MaxAttempts)) {
            return response()->json(['message' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.'], 429);
        }

        if (! $verifier->verify($operator, self::PasskeyPurpose, $payload)) {
            RateLimiter::hit($throttleKey, 60);
            $this->audit->record(AuditAction::MfaFailed, status: AuditStatus::Refused, operator: $operator, stepUpMethod: StepUp::MethodPasskey);

            return response()->json(['message' => 'The passkey could not be verified.'], 401);
        }

        $this->passed($request, $operator, StepUp::MethodPasskey);

        $intended = $request->session()->pull('url.intended');

        return response()->json([
            'result' => 'ok',
            'callback' => is_string($intended) ? $intended : ConsolePanelProvider::consoleUrl(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function validatedAssertion(Request $request): array
    {
        $request->validate([
            'id' => ['required', 'string'],
            'rawId' => ['required', 'string'],
            'type' => ['required', 'string'],
            'response' => ['required', 'array'],
            'response.userHandle' => ['nullable', 'string'],
        ]);

        /** @var array<string, mixed> $payload */
        $payload = $request->only(['id', 'rawId', 'type', 'response']);

        return $payload;
    }

    /**
     * In this order: a new session id, the MFA mark, the step-up window,
     * then the audit row.
     */
    private function passed(Request $request, Authenticatable $operator, string $method): void
    {
        RateLimiter::clear(self::throttleKey($operator));
        $request->session()->regenerate();
        $this->mfa->markVerified($operator);
        $this->stepUp->record($operator, $method);
        $this->audit->record(AuditAction::MfaVerified, operator: $operator, stepUpMethod: $method);
    }

    private function notEnrolled(): Response
    {
        return response()->view('ops::mfa-challenge', ['enrolled' => false, 'hasTotp' => false, 'hasPasskey' => false], 403);
    }
}
