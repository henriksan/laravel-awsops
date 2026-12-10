<?php

declare(strict_types=1);

namespace LaravelAwsOps\Audit;

enum AuditStatus: string
{
    /** A read or a check that went through. */
    case Ok = 'ok';

    /** Refused: wrong code, missing permission, guardrail. */
    case Refused = 'refused';

    /** Writes: written before the action runs, then settled. */
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
