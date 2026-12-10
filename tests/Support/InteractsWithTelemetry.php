<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Support\Collection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Nightwatch\Compatibility;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\NightwatchServiceProvider;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Telemetry\BatchCodec;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\TelemetryWiring;
use LaravelAwsOps\Telemetry\WriteTelemetryBatch;
use RuntimeException;
use Throwable;

/**
 * Boots telemetry on the database queue (the testing SQLite connection),
 * optionally with Nightwatch in request mode, and reads back what was
 * queued. Test files add it with uses(InteractsWithTelemetry::class) and
 * call flushTelemetry() after each test.
 */
trait InteractsWithTelemetry
{
    /** @var list<Throwable> what Nightwatch reported as unrecoverable */
    public array $unrecoverable = [];

    protected ?RecordingTelemetryWriter $telemetryWriter = null;

    /** @var (Closure(Application): void)|null runs after providers register, before they boot */
    private ?Closure $beforeTelemetryBoot = null;

    /**
     * @param  array<string, mixed>  $config
     * @param  (Closure(Application): void)|null  $beforeBoot  e.g. a binding the wiring must see
     */
    protected function bootTelemetry(array $config = [], bool $request = false, bool $nightwatch = true, ?Closure $beforeBoot = null): void
    {
        $this->beforeTelemetryBoot = $beforeBoot;

        if ($request) {
            $this->setOpsEnv('NIGHTWATCH_FORCE_REQUEST', '1');
        }

        $this->rebootWith(config: [
            'ops.telemetry.enabled' => true,
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'connection' => 'testing',
                'table' => 'jobs',
                'queue' => 'default',
                'retry_after' => 90,
                'after_commit' => false,
            ],
            'queue.failed.driver' => 'null',
            'cache.default' => 'array',
            'nightwatch.enabled' => true,
            ...$config,
        ], providers: $nightwatch ? [NightwatchServiceProvider::class] : []);

        $this->beforeTelemetryBoot = null;

        Schema::connection('testing')->create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $this->telemetryWriter = new RecordingTelemetryWriter;
        $this->app->instance(TelemetryWriter::class, $this->telemetryWriter);

        $this->unrecoverable = [];
        Nightwatch::handleUnrecoverableExceptionsUsing(function (Throwable $e): void {
            $this->unrecoverable[] = $e;
        });
    }

    /**
     * Testbench calls this after the providers register and before they
     * boot, when TelemetryWiring first runs.
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if ($this->beforeTelemetryBoot instanceof Closure) {
            ($this->beforeTelemetryBoot)($app);
        }
    }

    /**
     * @return Collection<int, \stdClass> the jobs on the telemetry queue
     */
    protected function telemetryRows(): Collection
    {
        return DB::connection('testing')->table('jobs')
            ->where('queue', TelemetryConfig::DefaultQueue)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return list<list<array<string, mixed>>> every queued batch, decoded
     */
    protected function pushedBatches(): array
    {
        return $this->telemetryRows()
            ->map(static fn (\stdClass $row): array => self::batchOf($row))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function batchOf(\stdClass $row): array
    {
        $job = self::jobOf($row);
        $records = BatchCodec::decode($job->payload);

        if ($records === null) {
            throw new RuntimeException('A queued telemetry batch does not decode.');
        }

        return $records;
    }

    protected static function jobOf(\stdClass $row): WriteTelemetryBatch
    {
        /** @var array{data: array{command: string}} $payload */
        $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
        $job = unserialize($payload['data']['command']);

        if (! $job instanceof WriteTelemetryBatch) {
            throw new RuntimeException('A telemetry row does not hold a WriteTelemetryBatch.');
        }

        return $job;
    }

    /**
     * A Nightwatch-shaped record of this type, unique by its seq.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function telemetryRecord(string $type, array $extra = []): array
    {
        static $sequence = 0;

        return ['t' => $type, 'trace_id' => 'trace-1', 'seq' => ++$sequence, ...$extra];
    }

    /** Dummy rows on the telemetry queue, for backpressure. */
    protected function insertTelemetryRows(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::connection('testing')->table('jobs')->insert([
                'queue' => TelemetryConfig::DefaultQueue,
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => time(),
                'created_at' => time(),
            ]);
        }
    }

    /**
     * One worker cycle on the database connection, as `php artisan` runs it:
     * Nightwatch sees CommandStarting('queue:work') and finishes each job's
     * execution through its own hooks.
     */
    protected function runWorkerOnce(string $queue = TelemetryConfig::DefaultQueue): int
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);

        return Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => $queue,
            '--once' => true,
            '--stop-when-empty' => true,
        ]);
    }

    protected function counter(TelemetryCounter $counter): ?int
    {
        return TelemetryCounters::fromConfig($this->app)->all()[$counter->value];
    }

    protected function flushTelemetry(): void
    {
        Env::getRepository()->clear('NIGHTWATCH_FORCE_REQUEST');
        TelemetryWiring::flushState();

        if (method_exists(NightwatchServiceProvider::class, 'flushState')) {
            NightwatchServiceProvider::flushState();
        }

        if (method_exists(WorkCommand::class, 'flushState')) {
            WorkCommand::flushState();
        }

        if (property_exists(Compatibility::class, 'context')) {
            Compatibility::$context = [];
        }

        Nightwatch::handleUnrecoverableExceptionsUsing(static function (): void {});
    }
}
