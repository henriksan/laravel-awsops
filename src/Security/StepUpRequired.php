<?php

declare(strict_types=1);

namespace LaravelAwsOps\Security;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class StepUpRequired extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('Confirm with a fresh two-factor code or passkey first: a write needs a step-up from the last '.intdiv(StepUp::MaxAgeSeconds, 60).' minutes.');
    }
}
