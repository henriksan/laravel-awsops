<?php

declare(strict_types=1);

namespace LaravelAwsOps\Actions;

use LaravelAwsOps\Audit\AuditStatus;

/**
 * What a console write did: Succeeded, Refused (a guard said no and nothing
 * was sent to AWS) or Failed (AWS said no), and the message the page shows.
 */
final readonly class ActionResult
{
    private function __construct(
        public AuditStatus $status,
        public string $message,
    ) {}

    public static function succeeded(string $message): self
    {
        return new self(AuditStatus::Succeeded, $message);
    }

    public static function refused(string $message): self
    {
        return new self(AuditStatus::Refused, $message);
    }

    public static function failed(string $message): self
    {
        return new self(AuditStatus::Failed, $message);
    }

    public function isSucceeded(): bool
    {
        return $this->status === AuditStatus::Succeeded;
    }
}
