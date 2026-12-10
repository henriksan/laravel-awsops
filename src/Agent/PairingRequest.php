<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Http\Request;

/**
 * A pairing request whose signature proves possession of the console key
 * it carries in its body (the signature's keyid is that key's
 * fingerprint). It is not a trusted key: the answer is signed only once
 * the pairing code is accepted (accept()).
 */
final readonly class PairingRequest
{
    public const string Attribute = 'ops_agent.pairing';

    public const string AcceptedAttribute = 'ops_agent.pairing_accepted';

    /**
     * @param  string  $publicKey  raw 32 bytes
     * @param  string  $requestSignatureMember  the request's ":b64:" signature, which the response signature covers
     */
    public function __construct(
        public string $keyId,
        public string $publicKey,
        public string $operator,
        public string $requestSignatureMember,
    ) {}

    public static function of(Request $request): ?self
    {
        $pairing = $request->attributes->get(self::Attribute);

        return $pairing instanceof self ? $pairing : null;
    }

    /** The pairing, only once its code was accepted. */
    public static function accepted(Request $request): ?self
    {
        return $request->attributes->get(self::AcceptedAttribute) === true ? self::of($request) : null;
    }

    public function accept(Request $request): void
    {
        $request->attributes->set(self::AcceptedAttribute, true);
    }
}
