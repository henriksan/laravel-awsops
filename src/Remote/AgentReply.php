<?php

declare(strict_types=1);

namespace LaravelAwsOps\Remote;

/**
 * A verified agent answer: signed by the pinned agent key, bound to the
 * request, recent and over the exact body. Signed refusals are replies too.
 */
final readonly class AgentReply
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public int $status,
        public array $body,
        public string $agentKeyId,
    ) {}

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function state(): ?string
    {
        $state = $this->body['state'] ?? null;

        return is_string($state) ? $state : null;
    }
}
