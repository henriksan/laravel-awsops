<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Filament\Pages\LiveLogs;
use LaravelAwsOps\Filament\Pages\Logs;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\LogFixtures;
use Livewire\Livewire;

// The page half of the platform module's LiveLogsTest, on the current app
// (platform).

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

it('lists only services with a log group as sources', function (): void {
    config()->set('ops.console.app', 'shop');
    $this->routeAws(['FilterLogEvents' => ['events' => []]]);

    // shop: web has a log group, worker has none.
    Livewire::test(LiveLogs::class)
        ->assertSet('services', ['web'])
        ->assertSee('Web')
        ->assertDontSee('Worker')
        ->set('services', ['web', 'worker'])
        ->assertSet('services', ['web']);

    expect(LiveLogs::getNavigationSort())->toBe(Logs::getNavigationSort() + 1);
});

it('polls with the cursor and appends redacted lines, capped at LiveTail::MaxLines', function (): void {
    CarbonImmutable::setTestNow(LogFixtures::LiveNow);
    $events = [];

    for ($i = 0; $i < LiveTail::MaxLines + 100; $i++) {
        $events[] = LogFixtures::liveEvent(sprintf('r%04d', $i), 50 - $i * 0.05, LogFixtures::RhoStream, "line {$i}");
    }

    $events[] = LogFixtures::liveEvent('secret', 1, LogFixtures::RhoStream, 'Authorization: Bearer abc.def');
    $aws = $this->routeAws(['FilterLogEvents' => LogFixtures::filterReplies([
        '/ecs/rhoaws|rho/' => $events,
        '/ecs/rhoaws-platform|platform/' => [LogFixtures::liveEvent('p1', 2, LogFixtures::WebStream, 'web line')],
    ])]);

    $page = Livewire::test(LiveLogs::class)
        ->assertSet('services', ['rho', 'platform', 'platform-ops', 'portal'])
        ->call('fetchLines')
        ->assertReturned(function (array $batch): bool {
            $messages = array_column($batch['lines'], 'message');

            return $batch['generation'] === 0
                && count($batch['lines']) === LiveTail::MaxLines
                && end($messages) === 'Authorization: [redacted]'
                && in_array('web line', $messages, true)
                && ! str_contains((string) json_encode($batch), 'abc.def');
        });

    $first = $aws->calls('FilterLogEvents');

    // The next poll starts from the cursor (the newest line seen, less the lag) and returns nothing seen before.
    CarbonImmutable::setTestNow(CarbonImmutable::parse(LogFixtures::LiveNow)->addSeconds(4));
    $page->call('fetchLines')->assertReturned(fn (array $batch): bool => $batch['lines'] === []);

    $second = array_slice($aws->calls('FilterLogEvents'), count($first));

    expect($first[0]['startTime'])->toBe(CarbonImmutable::parse(LogFixtures::LiveNow)->getTimestampMs() - LiveTail::FirstWindowMillis)
        ->and($second)->not->toBe([])
        ->and($second[0]['startTime'])->toBe(CarbonImmutable::parse(LogFixtures::LiveNow)->getTimestampMs() - 1000 - LiveTail::LagMillis);
});

it('rejects an over-long filter text without calling AWS', function (): void {
    $aws = $this->routeAws(['FilterLogEvents' => ['events' => []]]);

    Livewire::test(LiveLogs::class)
        ->set('filter', str_repeat('x', LiveTail::MaxPatternLength + 1))
        ->call('applyFilter')
        ->assertHasErrors('filter')
        ->assertSet('appliedFilter', '')
        ->assertSet('generation', 0);

    expect($aws->sent)->toBe([])
        ->and(AuditEntry::query()->where('action', AuditAction::TailLogs->value)->count())->toBe(0);
});

it('audits view.live_logs on mount and logs.tail once per start', function (): void {
    $aws = $this->routeAws(['FilterLogEvents' => LogFixtures::filterReplies([])]);
    $tails = fn () => AuditEntry::query()->where('action', AuditAction::TailLogs->value);

    $this->get('/ops/self/live-logs')->assertOk()->assertSee(['Live logs', 'Pause', 'Platform ops']);

    expect(AuditEntry::query()->where('action', AuditAction::ViewLiveLogs->value)->count())->toBe(1);

    $page = Livewire::test(LiveLogs::class)
        ->call('fetchLines')
        ->call('fetchLines');

    // Polling starts nothing new.
    expect($tails()->count())->toBe(0);

    $page->set('services', ['platform'])
        ->set('filter', 'player_token=abc wallet')
        ->call('applyFilter')
        ->assertSet('generation', 2)
        ->call('fetchLines');

    expect(AuditEntry::query()->where('action', AuditAction::ViewLiveLogs->value)->count())->toBe(2)
        ->and($tails()->count())->toBe(2)
        ->and($tails()->latest('id')->first()->details)->toBe(['app' => 'platform', 'services' => ['platform'], 'filter' => 'player_token=[redacted] wallet'])
        ->and(end($aws->sent)['args'])->toMatchArray(['logStreamNamePrefix' => 'platform/', 'filterPattern' => '"player_token=abc wallet"']);
});
