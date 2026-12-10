<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

/**
 * Who performs a console act, as AppWrites established it: the operator,
 * the fresh step-up (its method and the session's step-up time, never the
 * time of the act) and the console's Pending audit row.
 */
final readonly class OperatorAct
{
    public function __construct(
        public ?string $operatorId,
        public string $operatorName,
        public string $stepUpMethod,
        public int $stepUpAt,
        public int $auditEntryId,
    ) {}

    /** The signed Ops-Step-Up value: "{method}:{unix seconds}". */
    public function stepUpHeader(): string
    {
        return "{$this->stepUpMethod}:{$this->stepUpAt}";
    }
}
