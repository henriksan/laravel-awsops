<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Laravel\Nightwatch\Contracts\Ingest;
use RuntimeException;

/**
 * A Nightwatch ingest that records each call; throwOnWrite makes write() fail.
 */
final class FakeIngest implements Ingest
{
    /** @var list<array<mixed>> */
    public array $writes = [];

    /** @var list<array<mixed>> */
    public array $writesNow = [];

    public int $digests = 0;

    public int $flushes = 0;

    public int $pings = 0;

    public function __construct(public bool $throwOnWrite = false) {}

    public function write(array $record): void
    {
        if ($this->throwOnWrite) {
            throw new RuntimeException('FakeIngest write failed.');
        }

        $this->writes[] = $record;
    }

    public function writeNow(array $record): void
    {
        $this->writesNow[] = $record;
    }

    public function ping(): void
    {
        $this->pings++;
    }

    public function shouldDigest(bool $bool = true): void {}

    public function shouldDigestWhenBufferIsFull(bool $bool = true): void {}

    public function digest(): void
    {
        $this->digests++;
    }

    public function flush(): void
    {
        $this->flushes++;
    }
}
