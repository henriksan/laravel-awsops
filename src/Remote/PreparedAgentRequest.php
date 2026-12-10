<?php

declare(strict_types=1);

namespace LaravelAwsOps\Remote;

/**
 * A request to an agent that AgentClient::prepare() checked and signed,
 * ready to dispatch (alone or in an Http::pool) and to verify with
 * AgentClient::receive(). Holds no secret: the headers carry only the
 * signature, and the pinned key is public.
 */
final readonly class PreparedAgentRequest
{
    /**
     * @param  array<string, string>  $headers  the signed request headers
     * @param  string  $pinnedPublicKey  the agent's pinned public key, raw 32 bytes
     * @param  string  $requestSignatureMember  this request's signature, which the answer must be bound to
     */
    public function __construct(
        public string $method,
        public string $url,
        public string $body,
        public array $headers,
        public string $pinnedPublicKey,
        public string $agentKeyId,
        public string $requestSignatureMember,
    ) {}
}
