<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use Throwable;

/**
 * Telemetry counters in ops.telemetry.cache_store. Fail-open: a broken store
 * never surfaces, so counting can never fail a request or a job. Errors are
 * kept as their class and SQLSTATE only, never their message.
 */
final class TelemetryCounters
{
    private const string Prefix = 'ops:telemetry:';

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ?string $store,
    ) {}

    public static function fromConfig(Container $app): self
    {
        /** @var Config $config */
        $config = $app->make('config');

        return new self($app->make(CacheFactory::class), TelemetryConfig::fromConfig($config)->cacheStore);
    }

    public function bump(TelemetryCounter $counter, int $by = 1): void
    {
        if ($by <= 0) {
            return;
        }

        try {
            $key = self::Prefix.$counter->value;
            $store = $this->store();
            $store->add($key, 0);
            $store->increment($key, $by);
        } catch (Throwable) {
            // fail-open
        }
    }

    public function recordWrite(int $records): void
    {
        $this->bump(TelemetryCounter::WrittenBatches);
        $this->bump(TelemetryCounter::WrittenRecords, $records);

        try {
            $this->store()->forever(self::Prefix.'last_write_at', Carbon::now()->getTimestamp());
        } catch (Throwable) {
            // fail-open
        }
    }

    public function recordError(Throwable $e, ?string $sqlstate = null): void
    {
        if ($e instanceof TelemetryWriteFailed) {
            $sqlstate = $e->sqlstate;
        }

        try {
            $this->store()->forever(self::Prefix.'last_error', [
                'class' => $e::class,
                'sqlstate' => $sqlstate,
                'at' => Carbon::now()->getTimestamp(),
            ]);
        } catch (Throwable) {
            // fail-open
        }
    }

    /**
     * @return array<string, int|null> every counter; null when the store fails
     */
    public function all(): array
    {
        $values = [];

        foreach (TelemetryCounter::cases() as $counter) {
            try {
                $value = $this->store()->get(self::Prefix.$counter->value);
                $values[$counter->value] = is_numeric($value) ? (int) $value : 0;
            } catch (Throwable) {
                $values[$counter->value] = null;
            }
        }

        return $values;
    }

    public function lastWrite(): ?int
    {
        try {
            $value = $this->store()->get(self::Prefix.'last_write_at');

            return is_numeric($value) ? (int) $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{class: string, sqlstate: string|null, at: int}|null
     */
    public function lastError(): ?array
    {
        try {
            $value = $this->store()->get(self::Prefix.'last_error');
        } catch (Throwable) {
            return null;
        }

        if (! is_array($value) || ! is_string($value['class'] ?? null)) {
            return null;
        }

        $sqlstate = $value['sqlstate'] ?? null;
        $at = $value['at'] ?? 0;

        return [
            'class' => $value['class'],
            'sqlstate' => is_string($sqlstate) ? $sqlstate : null,
            'at' => is_numeric($at) ? (int) $at : 0,
        ];
    }

    /** The cache driver behind the store, e.g. redis or array. */
    public function storeDriver(): ?string
    {
        try {
            $name = $this->store ?? config('cache.default');
            $driver = is_string($name) ? config("cache.stores.{$name}.driver") : null;

            return is_string($driver) ? $driver : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function store(): Repository
    {
        return $this->cache->store($this->store);
    }
}
