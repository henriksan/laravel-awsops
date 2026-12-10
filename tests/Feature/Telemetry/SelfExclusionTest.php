<?php

declare(strict_types=1);

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Laravel\Nightwatch\Core;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Telemetry\BatchCodec;
use LaravelAwsOps\Telemetry\QueueIngest;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\WriteTelemetryBatch;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;
use LaravelAwsOps\Tests\Support\TelemetryProbeJob;

uses(InteractsWithTelemetry::class);

afterEach(fn () => $this->flushTelemetry());

beforeEach(function (): void {
    $this->bootTelemetry();

    // Only what each test writes: drop what Nightwatch recorded while booting.
    app(QueueIngest::class)->flush();

    // A real worker cycle. Artisan::call() skips the Symfony-to-Laravel
    // reroute that `php artisan` turns on in Kernel::handle(), so it is
    // turned on here: Nightwatch then sees CommandStarting('queue:work') and
    // CommandFinished as on a real worker, configures itself for jobs and
    // finishes the job's execution through its own hooks.
    $this->work = static function (): int {
        $kernel = app(ConsoleKernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);

        return Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'ops-telemetry',
            '--once' => true,
        ]);
    };
});

it('gives a queued job one batch', function (): void {
    TelemetryProbeJob::dispatch();
    app(QueueIngest::class)->flush(); // the dispatching execution is not under test

    expect($this->runWorkerOnce('default'))->toBe(0);

    $batches = $this->pushedBatches();
    $attempts = array_filter($batches[0] ?? [], static fn (array $record): bool => ($record['t'] ?? null) === 'job-attempt');

    expect($batches)->toHaveCount(1)
        ->and(array_column($attempts, 'name'))->toBe([TelemetryProbeJob::class])
        ->and(DB::connection('testing')->table('jobs')->where('queue', 'default')->count())->toBe(0);
});

it('never records a batch about pushing a batch', function (): void {
    $this->flushTelemetry();
    $this->bootTelemetry(request: true);
    Route::get('/twice', static fn (): string => 'ok');

    $this->get('/twice')->assertOk();
    app(Core::class)->prepareForRequest(Request::create('/twice'));
    $this->get('/twice')->assertOk();

    $aboutUs = collect($this->pushedBatches())->flatten(1)->filter(
        static fn (array $record): bool => str_contains((string) json_encode($record), str_replace('\\', '\\\\', WriteTelemetryBatch::class)),
    );

    expect($this->telemetryRows())->toHaveCount(2)
        ->and($aboutUs)->toHaveCount(0);
});

it('runs a pushed telemetry batch without queueing one about itself', function (): void {
    $records = [$this->telemetryRecord('query')];
    Queue::connection('database')->pushOn('ops-telemetry', new WriteTelemetryBatch('batch-run', BatchCodec::encode($records), 1));

    expect($this->runWorkerOnce())->toBe(0)
        ->and($this->telemetryWriter->calls)->toBe(1)
        ->and($this->telemetryWriter->batches)->toBe([$records])
        ->and($this->telemetryRows())->toHaveCount(0);
});

it('queues no new batch while processing a telemetry batch', function (): void {
    $records = [$this->telemetryRecord('query'), $this->telemetryRecord('query')];

    foreach ($records as $record) {
        app(QueueIngest::class)->write($record);
    }
    app(Core::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1);

    $started = [];
    Event::listen(CommandStarting::class, static function (CommandStarting $event) use (&$started): void {
        $started[] = $event->command;
    });

    expect(($this->work)())->toBe(0)
        ->and($started)->toBe(['queue:work']);

    expect($this->telemetryWriter->batches)->toBe([$records])
        ->and($this->telemetryRows())->toHaveCount(0);
});

it('does not queue a batch about a failing telemetry job', function (): void {
    $this->telemetryWriter->then(new RuntimeException('database down'));

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(Core::class)->digest();

    $original = $this->telemetryRows()->sole();
    $uuid = json_decode((string) $original->payload, true)['uuid'];

    ($this->work)();

    $rows = $this->telemetryRows();
    $jobAttemptsAboutUs = collect($this->pushedBatches())->flatten(1)->filter(
        static fn (array $record): bool => ($record['t'] ?? null) === 'job-attempt' && ($record['name'] ?? null) === WriteTelemetryBatch::class,
    );

    expect($this->telemetryWriter->calls)->toBe(1)
        ->and($rows)->toHaveCount(1)
        ->and(json_decode((string) $rows[0]->payload, true)['uuid'])->toBe($uuid)
        ->and((int) $rows[0]->attempts)->toBe(1)
        ->and($this->counter(TelemetryCounter::SelfExcluded))->toBeGreaterThanOrEqual(1)
        ->and($jobAttemptsAboutUs)->toHaveCount(0);
});

it('leaves the current execution undisturbed by a push', function (): void {
    $core = app(Core::class);
    $sampling = $core->sampling();

    expect($core->paused())->toBeFalse();

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($core->sampling())->toBe($sampling)
        ->and($core->paused())->toBeFalse();
});

it('writes with its own execution unsampled', function (): void {
    $core = app(Core::class);
    $core->sample(1.0);
    $probe = new class($core) implements TelemetryWriter
    {
        /** @var list<bool> */
        public array $sampling = [];

        public function __construct(private readonly Core $core) {}

        public function write(array $records): void
        {
            $this->sampling[] = $this->core->sampling();
        }
    };
    app()->instance(TelemetryWriter::class, $probe);

    app()->call([new WriteTelemetryBatch('batch-probe', BatchCodec::encode([$this->telemetryRecord('query')]), 1), 'handle']);

    expect($probe->sampling)->toBe([false]);
});

it('turns sampling off for its own execution', function (): void {
    $core = app(Core::class);
    $core->sample(1.0);

    expect($core->sampling())->toBeTrue();

    $records = [$this->telemetryRecord('query')];
    app()->call([new WriteTelemetryBatch('batch-self', BatchCodec::encode($records), 1), 'handle']);

    expect($core->sampling())->toBeFalse()
        ->and($this->telemetryWriter->batches)->toBe([$records]);
});
