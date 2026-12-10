<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Apps;
use LaravelAwsOps\Filament\Pages\Audit;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\FakeMember;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

/*
| The Apps page: this console (self) first, then every paired app; the four
| writes behind the Fleet permission and a step-up, Check per app, and no
| remote call while the page renders. Members are faked at the HTTP layer
| (FakeMember), one fake per test so a test can choose the signing key.
*/

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    Filament::setCurrentPanel('ops');

    $this->console = app(AppKeys::class)->create();
    $this->memberKey = KeyPair::generate();

    $this->portal = OpsApp::query()->create([
        'key' => 'portal',
        'name' => 'Portal',
        'base_url' => 'https://member.test',
        'environment' => 'production',
        'agent_public_key' => $this->memberKey->publicKeyBase64(),
        'agent_key_id' => $this->memberKey->keyId(),
        'scopes' => ['read'],
        'status' => AppStatus::Trusted,
    ]);
});

/** The last notification the page sent, as an array (title, body…), pulled the way assertNotified() pulls it. */
$lastNotification = static function (): array {
    app(NotificationMailbox::class)->flush();
    $component = new Notifications;
    $component->mount();
    $component->pullNotifications();

    return $component->notifications->last()?->toArray() ?? [];
};

it('lists this console first with its fingerprint, then each app with status, last seen and fingerprint', function (): void {
    FakeMember::fake('member.test', $this->memberKey);
    $this->actingAsVerifiedOperator(['infra_ops.view']);

    $html = $this->get('/ops/apps')->assertOk()->getContent();

    preg_match_all('/data-app-row="([^"]+)"/', $html, $rows);
    expect($rows[1])->toBe(['self', 'portal']);

    [$self, $portal] = array_slice(preg_split('/data-app-row="/', $html), 1);
    $self = strstr($self, '</tr>', true);
    $portal = strstr($portal, '</tr>', true);

    expect($self)->toContain('This console (local)')
        ->and($self)->toContain($this->console->keyId())
        ->and($portal)->toContain('Trusted')
        ->and($portal)->toContain('never')
        ->and($portal)->toContain($this->memberKey->keyId());
});

it('shows an untrusted app with its reason and how to recover', function (): void {
    $this->portal->forceFill(['status' => AppStatus::Untrusted, 'untrusted_reason' => 'wrong key'])->save();
    $this->actingAsVerifiedOperator(['infra_ops.view']);

    $html = $this->get('/ops/apps')->assertOk()->getContent();
    $portal = strstr((string) strstr($html, 'data-app-row="portal"'), '</tr>', true);

    expect($portal)->toContain('Untrusted')
        ->and($portal)->toContain('wrong key')
        ->and($portal)->toContain('Remove it and add it again');
});

it('renders without calling any app', function (): void {
    Http::fake();
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);

    $this->get('/ops/apps')->assertOk();

    Http::assertNothingSent();
});

it('hides every write without the Fleet permission', function (): void {
    $this->actingAsVerifiedOperator(['infra_ops.view']);

    Livewire::test(Apps::class)
        ->assertActionHidden('addApp')
        ->assertActionHidden('rotateConsoleKey')
        ->assertActionHidden(TestAction::make('editScopes')->arguments(['app' => 'portal']))
        ->assertActionHidden(TestAction::make('removeApp')->arguments(['app' => 'portal']));

    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet'], email: 'fleet@example.test');

    Livewire::test(Apps::class)
        ->assertActionVisible('addApp')
        ->assertActionVisible('rotateConsoleKey')
        ->assertActionVisible(TestAction::make('editScopes')->arguments(['app' => 'portal']))
        ->assertActionVisible(TestAction::make('removeApp')->arguments(['app' => 'portal']));
});

it('offers no Edit or Remove for self', function (): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);
    $this->steppedUp($user);

    $html = $this->get('/ops/apps')->assertOk()->getContent();
    $self = strstr((string) strstr($html, 'data-app-row="self"'), '</tr>', true);
    $portal = strstr((string) strstr($html, 'data-app-row="portal"'), '</tr>', true);

    expect($self)->not->toContain('editScopes')
        ->and($self)->not->toContain('removeApp')
        ->and($self)->not->toContain('check(')
        // Not vacuous: the portal row carries them.
        ->and($portal)->toContain('editScopes')
        ->and($portal)->toContain('removeApp')
        ->and($portal)->toContain('check(');
});

it('asks for a step-up before writes', function (): void {
    $message = 'Adding, re-scoping or removing an app and rotating the console key need a step-up:';
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);

    $this->get('/ops/apps')->assertOk()->assertSee($message);

    $this->steppedUp($user);

    $this->get('/ops/apps')->assertOk()->assertDontSee($message);
});

it('adds an app through the page and shows both fingerprints', function () use ($lastNotification): void {
    $shopKey = KeyPair::generate();
    FakeMember::fake('shop.test', $shopKey);
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);
    $this->steppedUp($user);

    Livewire::test(Apps::class)
        ->callAction('addApp', [
            'key' => 'shop',
            'name' => 'Shop',
            'environment' => 'production',
            'base_url' => 'https://shop.test',
            'code' => 'ABCDE-FGHJK',
            'scopes' => ['read'],
        ])
        ->assertHasNoFormErrors();

    $notification = $lastNotification();

    expect($notification['title'])->toBe('Done')
        ->and($notification['body'])->toContain($shopKey->keyId())
        ->and($notification['body'])->toContain($this->console->keyId())
        ->and(OpsApp::query()->where('key', 'shop')->exists())->toBeTrue();
});

it('refuses plain http from the page outside local', function () use ($lastNotification): void {
    Http::fake();
    $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);
    $this->steppedUp($user);

    Livewire::test(Apps::class)
        ->callAction('addApp', [
            'key' => 'shop',
            'name' => 'Shop',
            'environment' => 'production',
            'base_url' => 'http://member.test',
            'code' => 'ABCDE-FGHJK',
            'scopes' => ['read'],
        ]);

    $notification = $lastNotification();

    expect($notification['title'])->toBe('Refused')
        ->and($notification['body'])->toContain('Plain http is allowed only in the local environment')
        ->and(OpsApp::query()->where('key', 'shop')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('checks an app and records when it was seen', function (): void {
    FakeMember::fake('member.test', $this->memberKey);
    $this->actingAsVerifiedOperator(['infra_ops.view']);

    Livewire::test(Apps::class)->call('check', 'portal')->assertNotified('Done');

    expect($this->portal->fresh()->last_seen_at)->not->toBeNull();
});

it('checking an app that answers with another key marks it untrusted', function (): void {
    FakeMember::fake('member.test', KeyPair::generate());
    $this->actingAsVerifiedOperator(['infra_ops.view']);

    Livewire::test(Apps::class)->call('check', 'portal')->assertNotified('Failed');

    expect($this->portal->fresh()->status)->toBe(AppStatus::Untrusted)
        ->and(AuditEntry::query()->where('action', AuditAction::FleetAppUntrusted->value)->count())->toBe(1);
});

it('shows the rotation state', function (): void {
    $this->actingAsVerifiedOperator(['infra_ops.view']);
    $keys = app(AppKeys::class);

    $pending = $keys->beginRotation();

    $this->get('/ops/apps')->assertOk()
        ->assertSee('A rotation is in progress')
        ->assertSee($pending->keyId())
        ->assertDontSee('rotate again to finish');

    $keys->completeRotation();

    $this->get('/ops/apps')->assertOk()
        ->assertSee('rotate again to finish')
        ->assertSee($this->console->keyId())
        ->assertDontSee('A rotation is in progress');

    app(SettingsStore::class)->forget(AppKeys::RetiringSettingKey);

    $this->get('/ops/apps')->assertOk()->assertDontSee('rotate again to finish');
});

it('registers Apps after Audit', function (): void {
    expect(ConsolePanelProvider::Pages)->toContain(Apps::class)
        ->and(array_search(Apps::class, ConsolePanelProvider::Pages, true))
        ->toBe(array_search(Audit::class, ConsolePanelProvider::Pages, true) + 1);
});
