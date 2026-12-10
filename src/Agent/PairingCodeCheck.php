<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

/**
 * The outcome of checking a pairing code. The value is the fixed word the
 * member audits for a refusal; it never contains the code.
 */
enum PairingCodeCheck: string
{
    case Accepted = 'accepted';
    case Missing = 'no code';
    case Expired = 'expired';
    case Wrong = 'wrong code';
    case Used = 'used';
    case Malformed = 'malformed';
}
