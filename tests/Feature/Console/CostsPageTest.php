<?php

declare(strict_types=1);

use Aws\Command;
use Aws\Exception\AwsException;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use LaravelAwsOps\Costs\CostExplorer;
use LaravelAwsOps\Filament\Pages\Costs;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\CostFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

// The page half of the platform module's CostsTest, on the current app.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
});

it('needs view and the costs ability: view only → 403 and hidden navigation', function (): void {
    $aws = $this->routeAws(CostFixtures::routes());
    $this->actingAsVerifiedOperator(['infra_ops.view']);

    $this->get('/ops/self/costs')->assertForbidden();
    $this->get('/ops/audit')->assertOk()->assertDontSee(url('/ops/self/costs'));

    expect($aws->sent)->toBe([]);

    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator(['infra_ops.costs']);

    $this->get('/ops/audit')->assertForbidden();
    $this->get('/ops/self/costs')->assertForbidden();

    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.costs']);

    $this->get('/ops/audit')->assertOk()->assertSee(url('/ops/self/costs'));
});

it('shows month-to-date, forecast and per-service costs from the cache, sending GetCostAndUsage only on a cold cache', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $aws = $this->routeAws(CostFixtures::routes());
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.costs']);
    Filament::setCurrentPanel('ops');

    Livewire::test(Costs::class)
        ->assertSee(['November 2026', 'Month to date', '$30.62', 'Forecast month total', '$90.62', 'Last month', '$98.44'])
        ->assertSeeInOrder(['Amazon Relational Database Service', '$20.50', '$61.50', '$70.10', 'Amazon Elastic Container Service', '$10.12'])
        ->assertSee('Daily cost');

    expect($aws->calls('GetCostAndUsage'))->toHaveCount(3)
        ->and($aws->calls('GetCostForecast'))->toHaveCount(1);

    Livewire::test(Costs::class)->assertSee('$90.62')->call('$refresh')->assertSee('$30.62');

    expect($aws->calls('GetCostAndUsage'))->toHaveCount(3)
        ->and($aws->calls('GetCostForecast'))->toHaveCount(1);
});

it('refreshes on demand within the rate limit and refuses a second refresh inside it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $aws = $this->routeAws(CostFixtures::routes());
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.costs']);
    Filament::setCurrentPanel('ops');

    $page = Livewire::test(Costs::class);

    expect($aws->sent)->toHaveCount(4);

    $page->call('refreshCosts')->assertNotified('Refreshed');

    expect($aws->sent)->toHaveCount(8);

    $page->call('refreshCosts')->assertNotified('Refreshed recently');

    expect($aws->sent)->toHaveCount(8);

    $this->travel(CostExplorer::refreshSeconds())->seconds();
    $page->call('refreshCosts')->assertNotified('Refreshed');

    expect($aws->sent)->toHaveCount(12);
});

it('refuses a refresh without the costs ability', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $aws = $this->routeAws(CostFixtures::routes());
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.costs']);
    Filament::setCurrentPanel('ops');

    $page = Livewire::test(Costs::class);
    $sent = count($aws->sent);

    // The ability is withdrawn while the page is open.
    $this->actingAs($this->operator(['infra_ops.view'], email: 'other@example.test'));

    $page->call('refreshCosts')->assertForbidden();

    expect($aws->sent)->toHaveCount($sent);
});

it('shows "Cost Explorer is not enabled" from the AWS layer\'s message', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $aws = $this->routeAws(CostFixtures::routes(costAndUsage: new AwsException('not enabled', new Command('GetCostAndUsage'), [
        'code' => 'AccessDeniedException',
        'message' => 'User not enabled for cost explorer access',
        'response' => new Response(400),
    ])));
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.costs']);
    Filament::setCurrentPanel('ops');

    Livewire::test(Costs::class)
        ->assertOk()
        ->assertSee('Cost Explorer is not enabled for this AWS account.')
        ->assertDontSee('Month to date');

    // Without the month nothing else is asked.
    expect($aws->calls('GetCostForecast'))->toBe([])
        ->and($aws->calls('GetCostAndUsage'))->toHaveCount(1);
});

it('shows a paired app without cost tags as not configured and asks Cost Explorer nothing', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $aws = $this->routeAws(CostFixtures::routes());
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.costs']);
    Filament::setCurrentPanel('ops');
    // ops.aws.apps.platform has no cost_filters; a paired app with that key maps to it.
    OpsApp::query()->create([
        'key' => 'platform',
        'name' => 'Platform',
        'base_url' => 'https://platform.test',
        'environment' => 'production',
        'agent_public_key' => KeyPair::generate()->publicKeyBase64(),
        'agent_key_id' => 'k',
        'scopes' => ['read'],
        'status' => AppStatus::Trusted,
    ]);

    $this->get('/ops/platform/costs')
        ->assertOk()
        ->assertSee("No cost allocation tags for platform (ops.aws.apps.platform.cost_filters): the console never shows the whole account's costs as one app's.")
        ->assertDontSee('Month to date');

    Livewire::test(Costs::class, ['app' => 'platform'])->call('refreshCosts');

    expect($aws->calls('GetCostAndUsage'))->toBe([])
        ->and($aws->calls('GetCostForecast'))->toBe([]);

    // This console's own app without tags reads as before.
    Livewire::test(Costs::class, ['app' => 'self'])->assertSee('Month to date');

    expect($aws->calls('GetCostAndUsage'))->toHaveCount(3);
});
