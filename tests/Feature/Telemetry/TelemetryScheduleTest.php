<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\CountingProbe;

/*
 * D10: the NightOwl agent's maintenance and retention on the host's
 * scheduler, only when telemetry is on and its packages are installed,
 * whatever the roles (D1).
 */

beforeEach(function (): void {
    /** The scheduled event whose command ends with this name. */
    $this->scheduled = static function (string $command): ?ScheduledEvent {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_ends_with((string) $event->command, $command)) {
                return $event;
            }
        }

        return null;
    };
});

it('schedules maintenance and retention when telemetry is on', function (): void {
    $this->rebootWith(config: ['ops.telemetry.enabled' => true]);

    $maintain = ($this->scheduled)('ops:telemetry:maintain');
    $prune = ($this->scheduled)('nightowl:prune');

    expect(app(Schedule::class)->events())->toHaveCount(2)
        ->and($maintain)->not->toBeNull()
        ->and($maintain?->expression)->toBe('* * * * *')
        ->and($maintain?->onOneServer)->toBeTrue()
        ->and($maintain?->withoutOverlapping)->toBeTrue()
        ->and($maintain?->description)->toBe('ops-telemetry-maintain')
        ->and($prune)->not->toBeNull()
        ->and($prune?->expression)->toBe('30 3 * * *')
        ->and($prune?->onOneServer)->toBeTrue()
        ->and($prune?->withoutOverlapping)->toBeTrue();
});

it('follows prune_at', function (): void {
    $this->rebootWith(config: ['ops.telemetry.enabled' => true, 'ops.telemetry.maintenance.prune_at' => '04:15']);

    expect(($this->scheduled)('nightowl:prune')?->expression)->toBe('15 4 * * *');
});

it('falls back to 03:30 for an invalid prune_at', function (string $pruneAt): void {
    $this->rebootWith(config: ['ops.telemetry.enabled' => true, 'ops.telemetry.maintenance.prune_at' => $pruneAt]);

    expect(($this->scheduled)('nightowl:prune')?->expression)->toBe('30 3 * * *');
})->with(['25:00', '4:15', 'noon', '']);

it('never probes the packages when telemetry is off', function (): void {
    $nightwatch = new CountingProbe(true);
    $nightOwl = new CountingProbe(true);
    Requirements::detectNightwatchUsing(Closure::fromCallable($nightwatch));
    Requirements::detectNightOwlUsing(Closure::fromCallable($nightOwl));

    $this->rebootWith(config: ['ops.telemetry.enabled' => false]);

    expect(app(Schedule::class)->events())->toBe([])
        ->and($nightwatch->calls)->toBe(0)
        ->and($nightOwl->calls)->toBe(0);

    // Control: with telemetry on, the same probes are asked.
    $this->rebootWith(config: ['ops.telemetry.enabled' => true]);
    app(Schedule::class);

    expect($nightwatch->calls)->toBeGreaterThan(0)
        ->and($nightOwl->calls)->toBeGreaterThan(0);
});

it('schedules nothing when maintenance is opted out, telemetry is off, or a package is missing', function (): void {
    $this->rebootWith(config: ['ops.telemetry.enabled' => true, 'ops.telemetry.maintenance.enabled' => false]);
    expect(app(Schedule::class)->events())->toBe([]);

    $this->rebootWith(config: ['ops.telemetry.enabled' => false]);
    expect(app(Schedule::class)->events())->toBe([]);

    Requirements::detectNightOwlUsing(static fn (): bool => false);
    $this->rebootWith(config: ['ops.telemetry.enabled' => true]);
    expect(app(Schedule::class)->events())->toBe([]);

    Requirements::detectNightOwlUsing(null);
    Requirements::detectNightwatchUsing(static fn (): bool => false);
    $this->rebootWith(config: ['ops.telemetry.enabled' => true]);
    expect(app(Schedule::class)->events())->toBe([]);
});

it('works with both roles off', function (): void {
    $this->rebootWith(agent: false, console: false, config: ['ops.telemetry.enabled' => true]);

    expect(($this->scheduled)('ops:telemetry:maintain'))->not->toBeNull()
        ->and(($this->scheduled)('nightowl:prune'))->not->toBeNull()
        ->and(Artisan::all())->toHaveKeys(['ops:telemetry:status', 'ops:telemetry:maintain']);
});
