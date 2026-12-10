<?php

declare(strict_types=1);

namespace LaravelAwsOps\Support;

/**
 * What a page shows for one read: the data, or why there is none. Pages
 * render the state instead of failing when AWS says no. $data is set only
 * when isOk(); each reader documents what it holds.
 */
final readonly class ReadOutcome
{
    private function __construct(
        public ReadState $state,
        public mixed $data = null,
        public ?string $message = null,
    ) {}

    public static function ok(mixed $data): self
    {
        return new self(ReadState::Ok, $data);
    }

    public static function notPermitted(string $operation): self
    {
        return new self(ReadState::NotPermitted, message: "Not permitted: this app's AWS credentials may not call {$operation}. Grant it in the read policy of the task role, or of the app's role_arn.");
    }

    public static function unavailable(string $message): self
    {
        return new self(ReadState::Unavailable, message: $message);
    }

    /**
     * An outcome as it was read before (a cached read), message included.
     */
    public static function restored(ReadState $state, mixed $data, ?string $message): self
    {
        return $state === ReadState::Ok ? self::ok($data) : new self($state, message: $message);
    }

    public function isOk(): bool
    {
        return $this->state === ReadState::Ok;
    }

    public function isNotPermitted(): bool
    {
        return $this->state === ReadState::NotPermitted;
    }
}
