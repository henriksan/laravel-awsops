<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Console\ConsoleReads;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Filament\Pages\Logs;
use LaravelAwsOps\Logs\QueryTemplate;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\LogFixtures;
use Livewire\Livewire;

// The page half of the platform module's LogsTest, on the current app
// (platform): its services with a log group are the choices.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

/** Rebind ConsoleReads with a sleep that does not wait (and may move the clock); call after faking AWS. */
$rebindReads = static function (?Closure $sleep = null): void {
    app()->instance(ConsoleReads::class, new ConsoleReads(app(CurrentApp::class), app(AwsResolver::class), $sleep ?? static function (int $microseconds): void {}));
};

it('runs a template query over the selected range and shows redacted lines', function () use ($rebindReads): void {
    CarbonImmutable::setTestNow('2026-11-24 12:00:00');
    $aws = $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-1'], function (array $args): void {
            expect($args['logGroupNames'])->toBe(['/ecs/rhoaws-platform'])
                ->and($args['endTime'] - $args['startTime'])->toBe(6 * 3600)
                ->and($args['queryString'])->toContain((string) QueryTemplate::Errors->filterStage());
        }),
        AwsFixtures::expect('GetQueryResults', ['status' => 'Running', 'results' => []]),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults([
            ['2026-11-24 11:59:58.123', LogFixtures::WebStream, 'production.ERROR: wallet failed {"token":"tok-123456"}'],
        ])),
    );
    $rebindReads();

    Livewire::test(Logs::class)
        ->assertSet('service', 'rho')
        ->assertSee(['RHO', 'Platform', 'Platform ops', 'Portal'])
        ->set('service', 'platform')
        ->set('template', 'errors')
        ->set('range', '6h')
        ->call('run')
        ->assertHasNoErrors()
        ->assertSee(['1 lines', 'production.ERROR: wallet failed', '[redacted]', 'b1b2b3b4'])
        ->assertDontSee('tok-123456');

    expect($aws->count())->toBe(0);
});

it('audits logs.query with template and range, never the free text', function () use ($rebindReads): void {
    $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-2'], fn (array $args) => expect($args['queryString'])->toContain('hunter2-password')),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults([['2026-11-24 11:00:00.000', LogFixtures::RhoStream, 'Authorization: Bearer abc.def']])),
    );
    $rebindReads();

    Livewire::test(Logs::class)
        ->set('template', 'recent')
        ->set('range', '24h')
        ->set('text', 'hunter2-password')
        ->call('run')
        ->assertHasNoErrors()
        ->assertSee('Authorization: [redacted]')
        ->assertDontSee('abc.def');

    $query = AuditEntry::query()->where('action', AuditAction::QueryLogs->value)->sole();

    expect($query->target)->toBe('rho')
        ->and($query->details)->toMatchArray(['app' => 'platform', 'template' => 'recent', 'range' => '24h', 'result' => 'ok', 'rows' => 1])
        ->and($query->details)->not->toHaveKey('text')
        ->and((string) json_encode($query->details))->not->toContain('hunter2');
});

it('clamps an over-long range to 24 h and says so', function () use ($rebindReads): void {
    $aws = $this->fakeAws(
        AwsFixtures::expect('StartQuery', ['queryId' => 'q-3'], fn (array $args) => expect($args['endTime'] - $args['startTime'])->toBe(24 * 3600)),
        AwsFixtures::expect('GetQueryResults', LogFixtures::insightsResults([])),
    );
    $rebindReads();

    $page = Livewire::test(Logs::class)
        ->assertSee('At most 24 hours back (a longer range is cut to that)')
        ->set('range', '7d')
        ->call('run')
        ->assertHasErrors('range');

    // Refused before AWS: both replies are still queued.
    expect($aws->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', AuditAction::QueryLogs->value)->count())->toBe(0);

    $page->set('range', '24h')->call('run')->assertHasNoErrors()->assertSee('No lines.');

    expect($aws->count())->toBe(0);
});

it('shows "Timeout" when Insights keeps running', function () use ($rebindReads): void {
    CarbonImmutable::setTestNow('2026-11-24 12:00:00');
    $aws = $this->routeAws([
        'StartQuery' => ['queryId' => 'q-4'],
        'GetQueryResults' => LogFixtures::insightsResults([['2026-11-24 11:00:00.000', LogFixtures::RhoStream, 'so far']], 'Running'),
        'StopQuery' => ['success' => true],
    ]);
    $rebindReads(static function (int $microseconds): void {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMicroseconds($microseconds));
    });

    Livewire::test(Logs::class)
        ->call('run')
        ->assertSee(['Timeout: partial', 'so far']);

    expect($aws->calls('StopQuery'))->toBe([['queryId' => 'q-4']])
        ->and(AuditEntry::query()->where('action', AuditAction::QueryLogs->value)->sole()->details)->toMatchArray(['result' => 'ok', 'rows' => 1]);
});

it('audits view.logs once on mount', function (): void {
    $views = fn (): int => AuditEntry::query()->where('action', AuditAction::ViewLogs->value)->count();

    $this->get('/ops/self/logs')->assertOk()->assertSee('Contains (plain text)');

    expect($views())->toBe(1);

    Livewire::test(Logs::class)->call('$refresh')->call('$refresh');

    expect($views())->toBe(2);
});
