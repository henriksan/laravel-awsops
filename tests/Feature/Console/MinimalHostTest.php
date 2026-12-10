<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LaravelAwsOps\Actions\NodeActions;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview;
use LaravelAwsOps\Filament\Pages\Overview;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\InfraModeFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use LaravelAwsOps\Tests\Support\SecretsFixtures;

/*
| The console on a minimal host: the user model is Tests\Fixtures\User on
| Laravel's default users table plus Fortify's two_factor_* columns, with
| none of Filament's user contracts. Every page in ConsolePanelProvider::Pages
| is requested over HTTP, so the list (and this test) follows a split sprint.
*/

uses(InteractsWithConsole::class);

/** Every console ability, under the default names. */
$everyAbility = ['infra_ops.view', 'infra_ops.operate', 'infra_ops.artisan', 'infra_ops.secrets', 'infra_ops.costs', 'infra_ops.fleet', 'infra_ops.settings'];

/** Query parameters the detail pages need; the other pages ignore them. */
$detailParameters = ['issue' => 7, 'hash' => md5('POST /api/orders'), 'trace' => ApmFakes::Trace];

/** The infra-ops module's page order (its InfraOpsPanelProvider). */
$moduleOrder = [
    'LaravelAwsOps\\Filament\\Pages\\Overview',
    'LaravelAwsOps\\Filament\\Pages\\Nodes',
    'LaravelAwsOps\\Filament\\Pages\\InfraMode',
    'LaravelAwsOps\\Filament\\Pages\\Secrets',
    'LaravelAwsOps\\Filament\\Pages\\Settings',
    'LaravelAwsOps\\Filament\\Pages\\Alarms',
    'LaravelAwsOps\\Filament\\Pages\\Logs',
    'LaravelAwsOps\\Filament\\Pages\\LiveLogs',
    'LaravelAwsOps\\Filament\\Pages\\Database',
    'LaravelAwsOps\\Filament\\Pages\\Costs',
    'LaravelAwsOps\\Filament\\Pages\\Cache',
    'LaravelAwsOps\\Filament\\Pages\\Queues',
    'LaravelAwsOps\\Filament\\Pages\\Artisan',
    'LaravelAwsOps\\Filament\\Pages\\RunningItems',
    'LaravelAwsOps\\Filament\\Pages\\Audit',
    'LaravelAwsOps\\Filament\\Pages\\Apps',
    'LaravelAwsOps\\Filament\\Pages\\Fleet',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\ApplicationOverview',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\Requests',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\RouteDetail',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\RequestTimeline',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\Issues',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\IssueDetail',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\Jobs',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\Commands',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\ScheduledTasks',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\Queries',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\CacheKeys',
    'LaravelAwsOps\\Filament\\Pages\\Apm\\OutgoingRequests',
];

/** The registered pages as a dataset, keyed by short name. */
$registeredPages = static function (): array {
    $pages = [];

    foreach (ConsolePanelProvider::Pages as $page) {
        $pages[class_basename($page)] = [$page];
    }

    return $pages;
};

beforeEach(function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => false);
    $this->bootConsole();
    Filament::setCurrentPanel('ops');
});

it('uses a user model with none of Filament\'s user contracts, on the default users columns', function (): void {
    $laravelDefaults = ['id', 'name', 'email', 'email_verified_at', 'password', 'remember_token', 'created_at', 'updated_at'];
    $fortify = ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];
    $columns = Schema::getColumnListing('users');

    expect(class_implements(User::class))->not->toHaveKeys([FilamentUser::class, HasName::class, HasAvatar::class])
        ->and(array_diff($columns, [...$laravelDefaults, ...$fortify]))->toBe([])
        ->and($columns)->toContain('two_factor_secret', 'two_factor_confirmed_at');
});

it('renders every registered page for a minimal user model', function (string $page) use ($everyAbility, $detailParameters): void {
    $this->useAwsConfig(AwsAppsFixture::hosted());
    $this->routeAws([
        ...IsolationFixtures::routes(),
        ...SecretsFixtures::routes(SecretsFixtures::store(['rhoaws/platform-settings' => ['APP_NAME' => 'Platform']])),
    ]);
    $this->fakeRedis();
    config(['ops.apm.connection' => 'nightowl', 'ops.apm.write_connection' => 'nightowl_writer', 'ops.apm.environments' => ['shop']]);
    ApmFakes::overview();
    ApmFakes::requests();
    ApmFakes::issues();
    ApmFakes::breakdown('App\\Jobs\\SendInvoice');
    config(InfraModeFixtures::config());
    Http::preventStrayRequests();
    InfraModeFixtures::fake();
    app(SettingsStore::class)->set(InfraModeClient::TokenKey, InfraModeFixtures::Token);
    $this->actingAsVerifiedOperator($everyAbility);
    $this->withoutExceptionHandling();

    $response = $this->get($page::getUrl($detailParameters));

    if ($page === Overview::class) {
        $response->assertRedirect(ApplicationOverview::getUrl());

        return;
    }

    $response->assertOk()->assertSee($page::getNavigationLabel() ?: $page::getTitle());
})->with($registeredPages);

it('lists the pages in the module\'s order', function () use ($moduleOrder): void {
    $expected = array_values(array_filter($moduleOrder, static fn (string $page): bool => class_exists($page)));

    expect(ConsolePanelProvider::Pages)->toBe($expected)
        // Not vacuous: at least the first half of a split sprint is registered.
        ->and(count($expected))->toBeGreaterThanOrEqual(14);
});

it('boots the console with no AWS app, no APM connection and no Horizon, and every page shows its not-configured state', function () use ($everyAbility, $detailParameters): void {
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => []]);
    $aws = $this->routeAws(IsolationFixtures::routes());
    config(['ops.apm.connection' => null, 'ops.apm.write_connection' => null]);
    Http::fake();
    $this->actingAsVerifiedOperator($everyAbility);
    $this->withoutExceptionHandling();

    $notConfigured = [
        'Nodes' => 'No AWS app is configured (ops.aws.apps).',
        'InfraMode' => InfraModeClient::NotConfigured,
        'Alarms' => 'No AWS app is configured (ops.aws.apps).',
        'Secrets' => NodeActions::NoHostingApp,
        // Nothing to configure: every group shows, values from config.
        'Settings' => 'Agent limits',
        'Logs' => 'No AWS app is configured (ops.aws.apps).',
        'LiveLogs' => 'No AWS app is configured (ops.aws.apps).',
        'Database' => 'No AWS app is configured (ops.aws.apps).',
        'Costs' => 'No AWS app is configured (ops.aws.apps).',
        'Cache' => 'No AWS app is configured (ops.aws.apps).',
        'Queues' => 'No AWS app is configured (ops.aws.apps).',
        'RunningItems' => 'No AWS app is configured (ops.aws.apps).',
        // Local to the console: nothing to configure.
        'Artisan' => 'Run a command',
        'Audit' => 'Audit',
        'Apps' => 'This console',
        // Only this console's row placeholder and no paired app.
        'Fleet' => 'Loading…',
    ];

    expect(config('horizon'))->toBeNull();

    foreach (ConsolePanelProvider::Pages as $page) {
        $name = class_basename($page);
        $response = $this->get($page::getUrl($detailParameters));

        if ($page === Overview::class) {
            $response->assertRedirect(url('/ops/self/nodes'));

            continue;
        }

        $response->assertOk()->assertSee($notConfigured[$name] ?? NightOwlDatabase::NotConfigured);

        if ($name === 'Fleet') {
            expect(substr_count((string) $response->getContent(), 'data-fleet-row='))->toBe(1)
                ->and((string) $response->getContent())->toContain('data-fleet-row="self"');
        }

        if (! isset($notConfigured[$name])) {
            expect($page)->toStartWith('LaravelAwsOps\\Filament\\Pages\\Apm\\');
        }
    }

    expect($aws->sent)->toBe([]);
    Http::assertNothingSent();
});
