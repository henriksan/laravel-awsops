<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use LaravelAwsOps\Actions\ActionResult;

/**
 * What an act on an app did: succeeded, refused (nothing was done) or
 * failed, the message the page shows, the act's data, and whether the
 * console's audit row is settled later (a queued artisan run settles it).
 */
final readonly class ActResult
{
    public const string Succeeded = 'succeeded';

    public const string Refused = 'refused';

    public const string Failed = 'failed';

    private const int MaxMessageLength = 255;

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function __construct(
        public string $state,
        public string $message,
        public array $data,
        public bool $settledLater,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function succeeded(string $message, array $data = [], bool $settledLater = false): self
    {
        return new self(self::Succeeded, $message, $data, $settledLater);
    }

    public static function refused(string $message): self
    {
        return new self(self::Refused, $message, [], false);
    }

    public static function failed(string $message): self
    {
        return new self(self::Failed, $message, [], false);
    }

    /**
     * An agent's act answer (over HTTP, or AppActs in-process) as a result;
     * the one mapping both connections use.
     *
     * @param  array<array-key, mixed>  $body
     */
    public static function fromAnswer(int $status, array $body, string $appName, string $done): self
    {
        $state = $body['state'] ?? null;
        $message = is_string($body['message'] ?? null) ? $body['message'] : '';
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        return match (true) {
            $state === 'ok' => self::succeeded($done, $data),
            $state === 'refused' => self::refused(mb_substr($message, 0, self::MaxMessageLength)),
            $state === 'failed' => self::failed(mb_substr($message, 0, self::MaxMessageLength)),
            ($body['error'] ?? null) === 'unauthorized' => self::failed("{$appName} refused this console's signature."),
            ($body['error'] ?? null) === 'not_ready' => self::failed("{$appName} has no signing key yet."),
            ($body['error'] ?? null) === 'unavailable' => self::failed("{$appName} is unavailable."),
            default => self::failed("{$appName} answered with status {$status}."),
        };
    }

    public function isSucceeded(): bool
    {
        return $this->state === self::Succeeded;
    }

    public function isRefused(): bool
    {
        return $this->state === self::Refused;
    }

    public function toActionResult(): ActionResult
    {
        return match ($this->state) {
            self::Succeeded => ActionResult::succeeded($this->message),
            self::Refused => ActionResult::refused($this->message),
            default => ActionResult::failed($this->message),
        };
    }
}
