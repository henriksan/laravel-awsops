<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\Operators;
use Symfony\Component\HttpFoundation\Response;

/**
 * AuthenticateOperator for the console's routes outside the panel (the MFA
 * challenge, passkey step-up): a signed-in operator with the View
 * permission. A guest is sent to the sign-in URL, or answered 401.
 */
class EnsureOperator
{
    public function __construct(private readonly Operators $operators) {}

    public function handle(Request $request, Closure $next): Response
    {
        $operator = $this->operators->current();

        if ($operator === null) {
            $signIn = AuthenticateOperator::signInUrl();

            return $signIn === null
                ? response()->noContent(401)
                : redirect()->guest($signIn);
        }

        abort_unless(ConsolePermission::View->grantedTo($operator), 403);

        return $next($request);
    }
}
