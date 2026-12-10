<?php

declare(strict_types=1);

use Laravel\Nightwatch\Contracts\Ingest as IngestContract;
use Laravel\Nightwatch\Core;
use Laravel\Nightwatch\Ingest as NightwatchIngest;
use Laravel\Nightwatch\RecordsBuffer;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Telemetry\QueueIngest;
use LaravelAwsOps\Telemetry\TelemetryMode;
use LaravelAwsOps\Telemetry\TelemetryState;
use LaravelAwsOps\Telemetry\TelemetryWiring;
use LaravelAwsOps\Tests\Support\CountingProbe;
use LaravelAwsOps\Tests\Support\FakeIngest;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;
use NightOwl\Support\MultiIngest;
use NightOwl\Support\NightwatchIngestArguments;

uses(InteractsWithTelemetry::class);

afterEach(fn () => $this->flushTelemetry());

beforeEach(function (): void {
    $this->state = static fn (): TelemetryState => app(TelemetryState::class);

    /** The ingests a MultiIngest fans out to. */
    $this->targets = static fn (MultiIngest $multi): array => (new ReflectionProperty(MultiIngest::class, 'ingests'))->getValue($multi);

    $this->nightwatchIngest = static fn (): NightwatchIngest => new NightwatchIngest(...NightwatchIngestArguments::complete(NightwatchIngest::class, [
        'transmitTo' => '127.0.0.1:1',
        'connectionTimeout' => 0.1,
        'timeout' => 0.1,
        'streamFactory' => static fn () => throw new RuntimeException('no agent in tests'),
        'buffer' => new RecordsBuffer(length: 500),
        'tokenHash' => 'abcdefg',
    ], static fn (): object => app('events')));
});

it('leaves Nightwatch alone when telemetry is off', function (): void {
    $nightwatch = new CountingProbe(true);
    $nightOwl = new CountingProbe(true);
    Requirements::detectNightwatchUsing($nightwatch(...));
    Requirements::detectNightOwlUsing($nightOwl(...));

    $this->bootTelemetry(['ops.telemetry.enabled' => false]);

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('OPS_TELEMETRY_ENABLED')
        ->and($nightwatch->calls)->toBe(0)
        ->and($nightOwl->calls)->toBe(0);
});

it('stays off and keeps Nightwatch\'s ingest when the mode is unknown', function (): void {
    $this->bootTelemetry(['ops.telemetry.mode' => 'Alongside']);

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('"Alongside"')
        ->toContain('instead')
        ->toContain('alongside');
});

it('replaces Nightwatch\'s ingest in instead mode', function (): void {
    $this->bootTelemetry();

    expect(app(Core::class)->ingest)->toBe(app(QueueIngest::class))
        ->and(($this->state)()->connected)->toBeTrue()
        ->and(($this->state)()->mode)->toBe(TelemetryMode::Instead)
        ->and(($this->state)()->reason)->toContain('database/ops-telemetry');
});

it('fans out beside Nightwatch\'s ingest in alongside mode', function (): void {
    $this->bootTelemetry(['ops.telemetry.mode' => 'alongside']);
    $core = app(Core::class);
    $queue = app(QueueIngest::class);

    expect($core->ingest)->toBeInstanceOf(MultiIngest::class)
        ->and($core->ingest->contains($queue))->toBeTrue()
        ->and(($this->state)()->mode)->toBe(TelemetryMode::Alongside);

    $queue->flush(); // what Nightwatch recorded while booting
    $fake = new FakeIngest;
    $core->ingest = new MultiIngest($fake, $queue);
    $core->ingest->write($record = $this->telemetryRecord('query'));

    expect($fake->writes)->toBe([$record])
        ->and($queue->pending())->toBe(1);

    $core->ingest = new MultiIngest(new FakeIngest(throwOnWrite: true), $queue);
    $core->ingest->write($this->telemetryRecord('query'));

    expect($queue->pending())->toBe(2);
});

it('wires once however often it runs', function (string $mode): void {
    $this->bootTelemetry(['ops.telemetry.mode' => $mode]);
    $core = app(Core::class);
    $queue = app(QueueIngest::class);
    $before = $core->ingest;

    TelemetryWiring::wire(app());
    TelemetryWiring::wire(app());

    expect($core->ingest)->toBe($before);

    if ($mode === 'instead') {
        expect($core->ingest)->toBe($queue);

        return;
    }

    $targets = ($this->targets)($core->ingest);

    expect(array_values(array_filter($targets, static fn (object $ingest): bool => $ingest === $queue)))->toHaveCount(1)
        ->and(array_filter($targets, static fn (object $ingest): bool => $ingest instanceof MultiIngest))->toBe([]);
})->with(['instead', 'alongside']);

it('moves records Nightwatch buffered before the swap', function (): void {
    $this->bootTelemetry();

    $source = ($this->nightwatchIngest)();
    $source->write($first = $this->telemetryRecord('request'));
    $source->write($second = $this->telemetryRecord('query'));
    $to = QueueIngest::fromContainer(app());

    TelemetryWiring::handOver($source, $to, move: true);

    expect($to->pending())->toBe(2)
        ->and($source->buffer->all())->toBe([]);

    $copied = ($this->nightwatchIngest)();
    $copied->write($first);
    $copied->write($second);
    $alongside = QueueIngest::fromContainer(app());

    TelemetryWiring::handOver($copied, $alongside, move: false);

    expect($alongside->pending())->toBe(2)
        ->and($copied->buffer->all())->toBe([$first, $second]);

    // Anything but Nightwatch's own ingest is left alone.
    TelemetryWiring::handOver(new FakeIngest, $alongside, move: true);

    expect($alongside->pending())->toBe(2);
});

it('stays off with a clear reason when a package is missing', function (): void {
    Requirements::detectNightOwlUsing(static fn (): bool => false);

    $this->bootTelemetry();

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('nightowl/agent 2.4.8')
        ->toContain('composer require');
});

it('refuses to double-write next to NightOwl\'s own ingest', function (): void {
    $this->bootTelemetry(['nightowl.enabled' => true]);

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('NIGHTOWL_ENABLED');
});

it('stays off when Nightwatch is disabled', function (): void {
    $this->bootTelemetry(['nightwatch.enabled' => false]);

    expect(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('NIGHTWATCH_ENABLED');
});

it('stays off for a refused queue driver', function (): void {
    $this->bootTelemetry(['queue.default' => 'sync']);

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('sync');
});

it('matches the installed Ingest contract', function (): void {
    $reflected = TelemetryWiring::contractMethods();
    $declared = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        array_filter(
            (new ReflectionClass(QueueIngest::class))->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn (ReflectionMethod $method): bool => (new ReflectionClass(IngestContract::class))->hasMethod($method->getName()),
        ),
    );
    $sorted = static function (array $methods): array {
        sort($methods);

        return array_values($methods);
    };

    expect($reflected)->not->toBeEmpty()
        ->and((new ReflectionClass(IngestContract::class))->isInterface())->toBeTrue()
        ->and($sorted(TelemetryWiring::IngestMethods))->toBe($sorted($reflected))
        ->and($sorted($declared))->toBe($sorted(TelemetryWiring::IngestMethods))
        ->and(TelemetryWiring::supportsContract(TelemetryWiring::IngestMethods))->toBeTrue()
        ->and(TelemetryWiring::supportsContract($reflected))->toBeTrue()
        ->and(TelemetryWiring::supportsContract([...TelemetryWiring::IngestMethods, 'newMethod']))->toBeFalse();
});

it('checks the contract without loading QueueIngest', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/src/Telemetry/TelemetryWiring.php');
    $supports = substr($source, (int) strpos($source, 'public static function supportsContract'));
    $supports = substr($supports, 0, (int) strpos($supports, "\n    }\n"));

    expect($supports)->toContain('self::IngestMethods')
        ->not->toContain('QueueIngest')
        ->and(defined(QueueIngest::class.'::ContractMethods'))->toBeFalse();
});

it('logs a missing package once however often it wires', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'ops-wiring-');
    $previous = ini_set('error_log', (string) $log);

    try {
        Requirements::detectNightOwlUsing(static fn (): bool => false);
        $this->bootTelemetry();

        TelemetryWiring::wire(app());
        TelemetryWiring::wire(app());

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents((string) $log)), static fn (string $line): bool => str_contains($line, 'nightowl/agent')));

        expect(($this->state)()->connected)->toBeFalse()
            ->and(($this->state)()->reason)->toContain('nightowl/agent 2.4.8')
            ->toContain('https://github.com/henriksan/nightowl-agent')
            ->and($lines)->toHaveCount(1);
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        @unlink((string) $log);
    }
});

it('stays off for each refused driver, naming it', function (string $driver): void {
    $this->bootTelemetry([
        'queue.connections.refused' => ['driver' => $driver],
        'ops.telemetry.connection' => 'refused',
    ]);

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain("the {$driver} driver");
})->with(['sync', 'null']);

it('wires with both roles off', function (): void {
    $this->bootTelemetry(['ops.agent.enabled' => false, 'ops.console.enabled' => false]);

    expect(config('ops.agent.enabled'))->toBeFalse()
        ->and(config('ops.console.enabled'))->toBeFalse()
        ->and(($this->state)()->connected)->toBeTrue()
        ->and(app(Core::class)->ingest)->toBe(app(QueueIngest::class));
});

it('wires once more for a fresh Octane-style boot with the same singleton', function (string $mode): void {
    $this->bootTelemetry(['ops.telemetry.mode' => $mode]);
    $core = app(Core::class);
    $queue = app(QueueIngest::class);

    for ($i = 0; $i < 3; $i++) {
        TelemetryWiring::wire(app());
    }

    $queue->flush();
    $core->ingest->write($this->telemetryRecord('query'));

    // A write fans out to the queue ingest exactly once.
    expect($queue->pending())->toBe(1)
        ->and(($this->state)()->connected)->toBeTrue();
})->with(['instead', 'alongside']);

it('hands records Nightwatch buffered before boot to the queue ingest', function (string $mode): void {
    $record = ['t' => 'query', 'trace_id' => 'before-wiring', 'seq' => 0];

    $this->bootTelemetry(['ops.telemetry.mode' => $mode], beforeBoot: static function ($app) use ($record): void {
        $app->booting(static function () use ($app, $record): void {
            // Runs before the package's booting hook: Nightwatch's own ingest
            // has already buffered something when the swap happens.
            $app->make(Core::class)->ingest->write($record);
        });
    });

    $core = app(Core::class);
    $queue = app(QueueIngest::class);
    $queued = (new ReflectionProperty(QueueIngest::class, 'records'))->getValue($queue);

    expect($queued)->toContain($record);

    if ($mode === 'instead') {
        expect($core->ingest)->toBe($queue);

        return;
    }

    $previous = array_values(array_filter(($this->targets)($core->ingest), static fn (object $ingest): bool => $ingest instanceof NightwatchIngest))[0];

    expect($previous->buffer->all())->toContain($record);
})->with(['instead', 'alongside']);

it('fails open when attaching throws', function (): void {
    $this->bootTelemetry(beforeBoot: static function ($app): void {
        $app->bind(QueueIngest::class, static fn () => throw new RuntimeException('cannot build'));
    });

    expect(app(Core::class)->ingest)->toBeInstanceOf(NightwatchIngest::class)
        ->and(($this->state)()->connected)->toBeFalse()
        ->and(($this->state)()->reason)->toContain('RuntimeException');
});
