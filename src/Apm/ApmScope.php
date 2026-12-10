<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Carbon\CarbonImmutable;

/**
 * What an Application page shows: one NightOwl environment (its
 * environment column) over one range ending now. Times are UTC, as
 * NightOwl stores them. The end is the start of the current bucket, so the
 * last chart point is never a half-filled bucket.
 */
final readonly class ApmScope
{
    public CarbonImmutable $from;

    public CarbonImmutable $to;

    public function __construct(
        public string $environment,
        public ApmRange $range,
        ?CarbonImmutable $now = null,
    ) {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $bucket = $range->bucketSeconds();
        $this->to = CarbonImmutable::createFromTimestampUTC(intdiv($now->getTimestamp(), $bucket) * $bucket + $bucket);
        $this->from = $this->to->subSeconds($range->seconds());
    }

    /**
     * The scope a page's query string asks for, or the defaults: the first
     * offered environment and the last 24 hours. Unknown values fall back too.
     */
    public static function fromInput(?string $environment, ?string $range): self
    {
        return self::fromInputAmong(self::environments(), $environment, $range);
    }

    /**
     * The scope asked for among the given environments (non-empty strings
     * only; none offers 'production'), with fromInput()'s fallbacks: the
     * first environment and the last 24 hours.
     *
     * @param  list<string>  $environments
     */
    public static function fromInputAmong(array $environments, ?string $environment, ?string $range): self
    {
        $environments = array_values(array_filter($environments, static fn (string $name): bool => $name !== ''));

        if ($environments === []) {
            $environments = ['production'];
        }

        return new self(
            in_array($environment, $environments, true) ? $environment : $environments[0],
            ApmRange::tryFrom((string) $range) ?? ApmRange::Day,
        );
    }

    /**
     * The environments the pickers offer: ops.apm.environments (non-empty
     * strings only), or the app's own environment when it lists none.
     *
     * @return non-empty-list<string>
     */
    public static function environments(): array
    {
        $configured = config('ops.apm.environments');
        $environments = [];

        foreach (is_array($configured) ? $configured : [] as $environment) {
            if (is_string($environment) && $environment !== '' && ! in_array($environment, $environments, true)) {
                $environments[] = $environment;
            }
        }

        if ($environments === []) {
            $own = config('app.env');
            $environments[] = is_string($own) && $own !== '' ? $own : 'production';
        }

        return $environments;
    }

    public function tier(): RollupTier
    {
        return $this->range->tier();
    }

    public function table(string $type): string
    {
        return $this->tier()->table($type);
    }

    /**
     * Every bucket start in the range, oldest first, as 'Y-m-d H:i:s' keys
     * (the format Postgres returns a timestamp in).
     *
     * @return list<string>
     */
    public function buckets(): array
    {
        $buckets = [];

        for ($at = $this->from; $at->lessThan($this->to); $at = $at->addSeconds($this->range->bucketSeconds())) {
            $buckets[] = $at->format('Y-m-d H:i:s');
        }

        return $buckets;
    }

    /** A bucket's label on a chart's time axis. */
    public function bucketLabel(int|string $bucket): string
    {
        $at = CarbonImmutable::parse((string) $bucket, 'UTC');

        return $this->range->seconds() > 86_400 ? $at->format('d M H:i') : $at->format('H:i');
    }
}
