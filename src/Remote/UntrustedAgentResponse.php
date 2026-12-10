<?php

declare(strict_types=1);

namespace LaravelAwsOps\Remote;

use RuntimeException;

/**
 * An agent's answer that failed verification: unsigned, signed by another
 * key, stale, not over the received body, or not bound to the request.
 * The message names only the reason, never a header or body value.
 */
final class UntrustedAgentResponse extends RuntimeException
{
    public const string Unsigned = 'unsigned';

    public const string MalformedSignature = 'malformed signature';

    public const string WrongKey = 'wrong key';

    public const string Stale = 'stale';

    public const string DigestMismatch = 'digest mismatch';

    public const string BadSignature = 'bad signature';

    public const string UnexpectedAnswer = 'unexpected answer';

    public function __construct(public readonly string $reason, public readonly int $status)
    {
        parent::__construct("The agent's answer was not trusted ({$reason}).");
    }
}
