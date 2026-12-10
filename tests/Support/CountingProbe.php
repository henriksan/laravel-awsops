<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

final class CountingProbe
{
    public int $calls = 0;

    public function __construct(private bool $result) {}

    public function __invoke(): bool
    {
        $this->calls++;

        return $this->result;
    }
}
