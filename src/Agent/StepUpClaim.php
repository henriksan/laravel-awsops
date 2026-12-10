<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use LaravelAwsOps\Signing\HttpMessageSignature;

/**
 * The operator's step-up as the console asserts it in the signed
 * Ops-Step-Up header: the method and the unix time of the last step-up.
 */
final readonly class StepUpClaim
{
    public function __construct(
        public string $method,
        public int $at,
    ) {}

    /** The claim in a "{method}:{unix seconds}" header; null when malformed. */
    public static function parse(string $header): ?self
    {
        if (preg_match(HttpMessageSignature::StepUpPattern, $header) !== 1) {
            return null;
        }

        [$method, $digits] = explode(':', $header, 2);
        $at = filter_var($digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($at) ? new self($method, $at) : null;
    }

    public function header(): string
    {
        return "{$this->method}:{$this->at}";
    }
}
