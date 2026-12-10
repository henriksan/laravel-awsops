<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Apm\OverviewRead;
use LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview;
use LaravelAwsOps\Filament\Pages\Apm\CacheKeys;
use LaravelAwsOps\Filament\Pages\Apm\Commands;
use LaravelAwsOps\Filament\Pages\Apm\IssueDetail;
use LaravelAwsOps\Filament\Pages\Apm\Issues;
use LaravelAwsOps\Filament\Pages\Apm\Jobs;
use LaravelAwsOps\Filament\Pages\Apm\OutgoingRequests;
use LaravelAwsOps\Filament\Pages\Apm\Queries;
use LaravelAwsOps\Filament\Pages\Apm\Requests;
use LaravelAwsOps\Filament\Pages\Apm\RequestTimeline;
use LaravelAwsOps\Filament\Pages\Apm\RouteDetail;
use LaravelAwsOps\Filament\Pages\Apm\ScheduledTasks;
use LaravelAwsOps\Fleet\FleetCallRefused;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use Livewire\Livewire;

// Every Application page for this console (in-process, AppApm) and for a
// paired app (over its signed agent API, scope apm) shows the same data:
// both read one app here, through the same faked NightOwl reads, so every
// difference would come from the connection.

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet([
        'app.name' => 'Console Self',
        'ops.apm.connection' => 'nightowl',
        'ops.apm.write_connection' => 'nightowl_writer',
        'ops.apm.environments' => ['shop', 'shop-staging'],
    ]);
    $this->travelTo(Carbon::parse('2026-11-24 12:45:00', 'UTC'));
    $this->scopes = ApmFakes::overview();
    ApmFakes::requests();
    ApmFakes::issues();
    ApmFakes::breakdown('Shop\Jobs\SettleOrder');

    $this->m = $this->member();
    $this->registerApp($this->m, 'portal', ['read', 'apm', 'act:apm']);
    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

/** The outer HTML of the page's data-ops-app-state element, with the app's name and key replaced. */
$appState = static function (string $html, string $name, string $key): string {
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();
    $node = (new DOMXPath($document))->query("//*[@data-ops-app-state='apm']")->item(0);

    expect($node)->not->toBeNull();

    return str_replace([$name, "/{$key}/"], ['{app-name}', '/{app-key}/'], (string) $document->saveHTML($node));
};

it('renders the same APM data for this console and a paired app', function (string $page, string $read, array $query, string $endpoint) use ($appState): void {
    $self = Livewire::withQueryParams($query)->test($page, ['app' => 'self']);
    $selfOutcome = $self->instance()->{$read}();
    $selfHtml = $appState($self->html(), 'Console Self', 'self');

    $portal = Livewire::withQueryParams($query)->test($page, ['app' => 'portal']);
    $portalOutcome = $portal->instance()->{$read}();
    $portalHtml = $appState($portal->html(), 'Portal', 'portal');

    expect($selfOutcome->isOk())->toBeTrue()
        ->and($portalOutcome->state)->toBe($selfOutcome->state)
        ->and($portalOutcome->data)->toBe($selfOutcome->data)
        ->and($portalHtml)->toBe($selfHtml)
        ->and($this->m->paths)->toContain('/ops-agent/v1/apm/context')
        ->and($this->m->paths)->toContain('/ops-agent/v1/apm/'.$endpoint);
})->with([
    'ApplicationOverview' => [ApplicationOverview::class, 'overview', [], 'overview'],
    'Requests' => [Requests::class, 'routeRows', [], 'requests'],
    'RouteDetail' => [RouteDetail::class, 'detail', ['hash' => md5('POST /api/orders')], 'routes/'.md5('POST /api/orders')],
    'RequestTimeline' => [RequestTimeline::class, 'timeline', ['trace' => ApmFakes::Trace], 'timeline/'.ApmFakes::Trace],
    'Issues' => [Issues::class, 'issueRows', [], 'issues'],
    'IssueDetail' => [IssueDetail::class, 'detail', ['issue' => 7], 'issues/7'],
    'IssueDetail, no such issue' => [IssueDetail::class, 'detail', ['issue' => 8], 'issues/8'],
    'Jobs' => [Jobs::class, 'data', [], 'breakdown'],
    'Commands' => [Commands::class, 'data', [], 'breakdown'],
    'ScheduledTasks' => [ScheduledTasks::class, 'data', [], 'breakdown'],
    'Queries' => [Queries::class, 'data', [], 'breakdown'],
    'CacheKeys' => [CacheKeys::class, 'data', [], 'breakdown'],
    'OutgoingRequests' => [OutgoingRequests::class, 'data', [], 'breakdown'],
]);

it('shows the same unavailable state when NightOwl cannot be read', function () use ($appState): void {
    ApmFakes::overview(outcome: ReadOutcome::unavailable('NightOwl data is unavailable: the NightOwl database could not be read.'));

    $self = Livewire::test(ApplicationOverview::class, ['app' => 'self'])->assertSee('the NightOwl database could not be read');
    $portal = Livewire::test(ApplicationOverview::class, ['app' => 'portal'])->assertSee('the NightOwl database could not be read');

    expect($portal->instance()->overview()->state)->toBe($self->instance()->overview()->state)
        ->and($appState($portal->html(), 'Portal', 'portal'))->toBe($appState($self->html(), 'Console Self', 'self'));
});

it('redacts the same way on both', function (): void {
    // A loop, not a dataset: Pest would take the value 'self' for a callable.
    foreach (['self', 'portal'] as $app) {
        Livewire::withQueryParams(['hash' => md5('POST /api/orders')])->test(RouteDetail::class, ['app' => $app])
            ->assertSee('token=[redacted]')
            ->assertDontSee('token=*');

        Livewire::withQueryParams(['trace' => ApmFakes::Trace])->test(RequestTimeline::class, ['app' => $app])
            ->assertSee('token=[redacted]')
            ->assertDontSee('token=*');
    }

    expect($this->m->paths)->toContain('/ops-agent/v1/apm/timeline/'.ApmFakes::Trace);
});

it('offers the paired app\'s own environments and reads under its config', function (): void {
    $this->m->config = ['ops.apm.environments' => ['portal-prod']];

    $portal = Livewire::test(ApplicationOverview::class, ['app' => 'portal'])
        ->assertSeeHtml('<option value="portal-prod"')
        ->assertDontSeeHtml('<option value="shop"')
        ->assertSet('environment', 'portal-prod');

    expect($portal->instance()->environmentOptions())->toBe(['portal-prod'])
        ->and($this->scopes)->not->toBeEmpty()
        ->and(array_unique(array_map(static fn (ApmScope $scope): string => $scope->environment, $this->scopes->getArrayCopy())))->toBe(['portal-prod'])
        // The console's own config is back after each agent call.
        ->and(config('ops.apm.environments'))->toBe(['shop', 'shop-staging']);
});

it('says APM is not configured on the paired app', function (): void {
    app()->forgetInstance(OverviewRead::class);
    $this->m->config = ['ops.apm.connection' => null];

    Livewire::test(ApplicationOverview::class, ['app' => 'portal'])
        ->assertOk()
        ->assertSee(NightOwlDatabase::NotConfigured);
});

it('shows the refusal when the registry does not grant apm', function (): void {
    $billing = $this->member('billing.test');
    $this->registerApp($billing, 'billing', ['read']);

    Livewire::test(ApplicationOverview::class, ['app' => 'billing'])
        ->assertOk()
        ->assertSee((new FleetCallRefused(FleetCallRefused::ScopeNotGranted, 'billing'))->getMessage());

    expect($billing->paths)->toBe([]);
});

it('shows the agent\'s own refusal when its cap leaves out apm', function (): void {
    $this->m->config = ['ops.agent.scopes' => ['read']];

    Livewire::test(ApplicationOverview::class, ['app' => 'portal'])
        ->assertOk()
        ->assertSee('Portal does not let this console read this (its ops.agent.scopes).');

    expect($this->m->paths)->toBe(['/ops-agent/v1/apm/context']);
});

it('404s an unknown app key', function (): void {
    $this->get('/ops/nope/application')->assertNotFound();
});
