<?php

declare(strict_types=1);

namespace LaravelAwsOps\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who may operate the console, and what they may do. The host app decides
 * how operators sign in; the package only asks these questions.
 */
interface Operators
{
    /** The signed-in operator on the configured guard, or null (guest, or not an instance of the operator model). */
    public function current(): ?Authenticatable;

    /** Null $operator means current(); false when there is no operator. */
    public function can(string $ability, ?Authenticatable $operator = null): bool;

    /** True only if the operator has a confirmed TOTP secret this implementation can verify. */
    public function hasTotp(?Authenticatable $operator = null): bool;

    /** Checks a TOTP code for the operator (null means current()); false when it cannot be verified. */
    public function verifyTotp(#[\SensitiveParameter] string $code, ?Authenticatable $operator = null): bool;

    /** name, then e-mail, then the auth identifier; null when there is no operator. */
    public function displayName(?Authenticatable $operator = null): ?string;
}
