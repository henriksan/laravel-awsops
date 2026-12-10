<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Security\OperatorMfa;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after AuthenticateOperator (or EnsureOperator) on every console
 * request, Livewire updates included. An operator with neither a confirmed
 * TOTP nor a passkey is refused; one with either is sent to the challenge
 * until it was passed in this session. Anything but GET is refused outright.
 */
class EnsureOperatorMfa
{
    public function __construct(
        private readonly OperatorMfa $mfa,
        private readonly Operators $operators,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $operator = $this->operators->current();

        if (! $this->mfa->isEnrolled($operator)) {
            if ($request->isMethod('GET')) {
                return response()->view('ops::mfa-challenge', ['enrolled' => false, 'hasTotp' => false, 'hasPasskey' => false], 403);
            }

            abort(403, 'The ops console needs two-factor authentication.');
        }

        if (! $this->mfa->isVerified($operator)) {
            if ($request->isMethod('GET')) {
                return redirect()->guest(route('ops.console.mfa'));
            }

            abort(403, 'Confirm your two-factor code or passkey first.');
        }

        return $next($request);
    }
}
