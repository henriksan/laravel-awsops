<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;

/**
 * One claim per telemetry batch, taken before the batch is written, so a
 * redelivered batch is never written twice. Store failures propagate: the
 * job retries rather than writing unclaimed.
 */
final class BatchClaims
{
    private const string Prefix = 'ops:telemetry:batch:';

    private const string Writing = 'writing';

    private const string Written = 'written';

    private const string Ambiguous = 'ambiguous';

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ?string $store,
        private readonly int $ttl,
    ) {}

    public static function fromConfig(Container $app): self
    {
        /** @var Config $config */
        $config = $app->make('config');
        $telemetry = TelemetryConfig::fromConfig($config);

        return new self($app->make(CacheFactory::class), $telemetry->cacheStore, $telemetry->claimTtl);
    }

    public function claim(string $id): ClaimResult
    {
        $key = self::Prefix.$id;

        if ($this->store()->add($key, self::Writing, $this->ttl)) {
            return ClaimResult::Claimed;
        }

        return match ($this->store()->get($key)) {
            self::Written, self::Ambiguous => ClaimResult::Written,
            default => ClaimResult::Interrupted,
        };
    }

    public function release(string $id): void
    {
        $this->store()->forget(self::Prefix.$id);
    }

    public function markWritten(string $id): void
    {
        $this->store()->put(self::Prefix.$id, self::Written, $this->ttl);
    }

    public function markAmbiguous(string $id): void
    {
        $this->store()->put(self::Prefix.$id, self::Ambiguous, $this->ttl);
    }

    private function store(): Repository
    {
        return $this->cache->store($this->store);
    }
}
