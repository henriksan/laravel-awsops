<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Concerns;

use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Security\Passkeys;
use LaravelAwsOps\Security\StepUp;

/**
 * For pages with writes: a TOTP step-up form (ops::partials.step-up, which
 * adds "Confirm with passkey" when one is offered). A write still calls
 * StepUp::ensure() itself.
 */
// Used by the console's pages as later work adds them.
// @phpstan-ignore trait.unused
trait ConfirmsStepUp
{
    public string $stepUpCode = '';

    public ?string $stepUpError = null;

    public function confirmStepUp(): void
    {
        $this->stepUpError = null;
        $operator = app(Operators::class)->current();

        if ($operator === null || ! app(StepUp::class)->confirm($operator, $this->stepUpCode)) {
            $this->stepUpError = 'That code is not right.';
        }

        $this->stepUpCode = '';
    }

    public function isSteppedUp(): bool
    {
        return app(StepUp::class)->isFresh(app(Operators::class)->current());
    }

    public function stepUpPasskeyOffered(): bool
    {
        return app(Passkeys::class)->offeredTo(app(Operators::class)->current());
    }
}
