<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

/**
 * The result of one act: ok, refused or failed, with the HTTP status the
 * agent answers with. body() is exactly the agent's JSON answer.
 */
final readonly class ActOutcome
{
    public const string Ok = 'ok';

    public const string Refused = 'refused';

    public const string Failed = 'failed';

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function __construct(
        public string $state,
        public int $status,
        public ?string $message,
        public array $data,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function ok(array $data, int $status = 200): self
    {
        return new self(self::Ok, $status, null, $data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function refused(string $message, int $status, array $data = []): self
    {
        return new self(self::Refused, $status, $message, $data);
    }

    public static function failed(string $message, int $status = 409): self
    {
        return new self(self::Failed, $status, $message, []);
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return match ($this->state) {
            self::Ok => ['state' => self::Ok, 'data' => $this->data],
            self::Refused => [
                'state' => self::Refused,
                'message' => (string) $this->message,
                ...($this->data === [] ? [] : ['data' => $this->data]),
            ],
            default => ['state' => self::Failed, 'message' => (string) $this->message],
        };
    }
}
