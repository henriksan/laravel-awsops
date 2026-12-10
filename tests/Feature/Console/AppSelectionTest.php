<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Filament\AppSwitcher;
use LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview;
use LaravelAwsOps\Filament\Pages\Apps;
use LaravelAwsOps\Filament\Pages\Audit;
use LaravelAwsOps\Filament\Pages\InfraMode;
use LaravelAwsOps\Filament\Pages\Nodes;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Filament\Pages\Secrets;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

// App-scoped pages live at {path}/{app}/{slug}: the URL's key is the
// selection, kept in a locked property across Livewire updates; global
// pages keep their URLs. The top-bar switcher reads the registry only.

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet();
    $this->useTwoAwsApps();
    $this->registerApp($this->member());
    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

$views = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->get();

it('puts the app key in the URL of app pages', function (): void {
    expect(Queues::getUrl(['app' => 'portal']))->toEndWith('/ops/portal/queues')
        ->and(app(SelectedApp::class)->key())->toBeNull()
        ->and(Queues::getUrl())->toEndWith('/ops/self/queues');
});

it('remembers the app an app page was opened for', function (): void {
    $this->get('/ops/portal/nodes')->assertOk();

    expect(session(SelectedApp::SessionKey))->toBe('portal');

    // A fresh selection: the next request's links follow the remembered app.
    app()->forgetScopedInstances();

    expect(Nodes::getUrl())->toEndWith('/ops/portal/nodes');
});

it('answers 404 for an unknown key and changes nothing', function () use ($views): void {
    $this->withSession([SelectedApp::SessionKey => 'portal']);

    $this->get('/ops/nope/queues')->assertNotFound();

    expect(session(SelectedApp::SessionKey))->toBe('portal')
        ->and($views(AuditAction::ViewQueues))->toHaveCount(0)
        ->and(AuditEntry::query()->count())->toBe(0);
});

it('keeps the pages under the reserved segments', function (): void {
    config(['ops.apm.connection' => 'nightowl', 'ops.apm.environments' => ['shop']]);

    $this->get('/ops/self/application/cache')
        ->assertOk()
        ->assertSee('Cache')
        ->assertSee('wire:name="LaravelAwsOps\\Filament\\Pages\\Apm\\CacheKeys"', escape: false)
        ->assertDontSee('wire:name="LaravelAwsOps\\Filament\\Pages\\Cache"', escape: false);

    // The old global URL is gone, and never renders the Cache page of an app named "application".
    $old = $this->get('/ops/application/cache')->assertNotFound();

    expect(str_contains((string) $old->getContent(), 'wire:name="LaravelAwsOps\\Filament\\Pages\\Cache"'))->toBeFalse();

    $response = $this->get('/ops/horizon/queues');

    expect(str_contains((string) $response->getContent(), 'wire:name="LaravelAwsOps\\Filament\\Pages\\Queues"'))->toBeFalse();
});

it('keeps the URLs of global pages', function (): void {
    foreach ([Audit::class, Apps::class, Secrets::class, InfraMode::class] as $page) {
        expect($page::getUrl())->toBe(url('/ops/'.$page::getSlug()));
    }

    // The APM pages are app-scoped: self while it is the remembered app.
    expect(ApplicationOverview::getUrl())->toBe(url('/ops/self/application'));
});

it('locks the app key', function (): void {
    Livewire::test(Queues::class, ['app' => 'portal'])->set('app', 'self');
})->throws(CannotUpdateLockedPropertyException::class);

it('keeps an open page on its app when another tab remembers another', function (): void {
    $page = Livewire::test(Queues::class, ['app' => 'portal']);

    // The other tab: remembered self; the next request starts on self.
    app(SelectedApp::class)->remember('self');
    app(SelectedApp::class)->select('self');

    $page->call('$refresh');

    $connection = (fn (): ?AppConnection => $this->connection())->call($page->instance());

    expect(app(SelectedApp::class)->key())->toBe('portal')
        ->and($connection?->key())->toBe('portal')
        ->and($page->get('app'))->toBe('portal');
});

it('audits a view with the app key as target', function () use ($views): void {
    // No AWS app: the pages render their not-configured state, no AWS call.
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => []]);

    $this->get('/ops/portal/database')->assertOk();

    expect($views(AuditAction::ViewDatabase))->toHaveCount(1)
        ->and($views(AuditAction::ViewDatabase)->sole()->target)->toBe('portal');

    $this->get('/ops/self/database')->assertOk();

    expect($views(AuditAction::ViewDatabase)->pluck('target')->all())->toBe(['portal', 'self']);
});

it('keeps the navigation on the page\'s app', function (): void {
    $this->get('/ops/portal/queues')
        ->assertOk()
        ->assertSee(url('/ops/portal/logs'))
        ->assertDontSee(url('/ops/self/logs'));
});

it('offers every log group of a log-only paired app', function (): void {
    OpsApp::query()->where('key', 'portal')->update([
        'aws_services' => json_encode([]),
        'aws_log_groups' => json_encode(['/ecs/web', '/ecs/worker']),
    ]);

    expect(config('ops.aws.apps.portal'))->toBeNull();

    $this->get('/ops/portal/logs')
        ->assertOk()
        ->assertSeeInOrder(['<option value="log:1"', '/ecs/web', '<option value="log:2"', '/ecs/worker'], escape: false);

    $this->get('/ops/portal/live-logs')
        ->assertOk()
        ->assertSeeInOrder(['/ecs/web', '/ecs/worker']);
});

it('lists self first, then every app, linking each to the same page', function (): void {
    $this->registerApp($this->member('shop.test'), 'shop')
        ->forceFill(['name' => '<b>x</b>', 'environment' => 'staging', 'status' => AppStatus::Untrusted])
        ->save();
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => []]);

    $this->get('/ops/portal/nodes')
        ->assertOk()
        ->assertSeeInOrder(['data-app-switcher-entry="self"', 'data-app-switcher-entry="portal"', 'data-app-switcher-entry="shop"'], escape: false)
        ->assertSee(url('/ops/self/nodes'))
        ->assertSee(url('/ops/shop/nodes'))
        ->assertSee('data-app-switcher-current="true"', escape: false)
        ->assertSee('&lt;b&gt;x&lt;/b&gt;', escape: false)
        ->assertDontSee('<b>x</b>', escape: false);

    $html = AppSwitcher::render([Nodes::class]);

    expect($html)->toMatch('#data-app-switcher-entry="portal"[^>]*data-app-switcher-current="true"#')
        ->and($html)->toContain('href="'.url('/ops/portal/nodes').'"')
        ->and($html)->toMatch('#fi-color-danger[^>]*data-app-switcher-status="Untrusted"|data-app-switcher-status="Untrusted"[^>]*fi-color-danger#');

    // From a global page: each app's Queues.
    $this->get('/ops/audit')
        ->assertOk()
        ->assertSee(url('/ops/portal/queues'))
        ->assertSee(url('/ops/shop/queues'))
        ->assertSee(url('/ops/self/queues'));

    Http::assertNothingSent();
});
