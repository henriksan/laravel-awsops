<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Settings;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Settings\OpsSettings;
use LaravelAwsOps\Settings\SettingsEditor;
use LaravelAwsOps\Settings\SettingsOverlay;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

// The Settings page: the settings permission to open it, a fresh step-up
// for every change, one audit entry per change (old and new values; the
// GitHub token only as set or cleared), a value set here wins over config.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole(['ops.agent.rate_limit' => 300, 'ops.telemetry.sampling.requests' => 1.0]);
    Filament::setCurrentPanel('ops');
});

$editor = static function (bool $freshStepUp = true) {
    $user = test()->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.settings']);

    if ($freshStepUp) {
        test()->steppedUp($user);
    }

    return $user;
};

$lastAudit = static fn (): ?AuditEntry => AuditEntry::query()->where('action', AuditAction::SettingsChange->value)->latest('id')->first();

it('is a console page behind its own permission', function (): void {
    expect(ConsolePanelProvider::Pages)->toContain(Settings::class)
        ->and(ConsolePermission::Settings->ability())->toBe('infra_ops.settings');

    $this->actingAsVerifiedOperator(['infra_ops.view']);
    expect(Settings::canAccess())->toBeFalse();

    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.settings'], email: 'settings@example.test');
    expect(Settings::canAccess())->toBeTrue();
});

it('shows every group, where each value comes from, and that telemetry on/off needs a restart', function () use ($editor): void {
    $editor();

    Livewire::test(Settings::class)
        ->assertOk()
        ->assertSee(['Infra mode', 'Telemetry', 'APM', 'Agent limits', 'GitHub token', 'Not set'])
        ->assertSeeHtml('data-setting="ops.telemetry.sampling.requests"')
        ->assertSeeHtml('data-restart')
        ->assertSet('inputs.ops__agent__rate_limit', '300');
});

it('saves a changed value after a step-up, applies it at once and audits old and new', function () use ($editor, $lastAudit): void {
    $editor();

    Livewire::test(Settings::class)
        ->set('inputs.ops__telemetry__sampling__requests', '0.1')
        ->call('save', OpsSettings::GroupTelemetry)
        ->assertSet('formError', null)
        ->assertSet('inputs.ops__telemetry__sampling__requests', '0.1')
        ->assertSee('This page');

    $audit = $lastAudit();

    expect(config('ops.telemetry.sampling.requests'))->toBe(0.1)
        ->and(app(OpsSettings::class)->stored())->toBe(['ops.telemetry.sampling.requests' => 0.1])
        ->and($audit?->status)->toBe(AuditStatus::Succeeded->value)
        ->and($audit?->details)->toBe(['changes' => ['ops.telemetry.sampling.requests' => ['from' => '1', 'to' => '0.1']]]);
});

it('refuses a change without a fresh step-up, and audits the refusal', function () use ($editor, $lastAudit): void {
    $editor(freshStepUp: false);

    Livewire::test(Settings::class)
        ->set('inputs.ops__agent__rate_limit', '600')
        ->call('save', OpsSettings::GroupAgent)
        ->assertNotSet('formError', null);

    expect(app(OpsSettings::class)->stored())->toBe([])
        ->and(config('ops.agent.rate_limit'))->toBe(300)
        ->and($lastAudit()?->status)->toBe(AuditStatus::Refused->value);
});

it('refuses a bad value and stores nothing', function (string $field, string $value) use ($editor): void {
    $editor();

    Livewire::test(Settings::class)
        ->set("inputs.{$field}", $value)
        ->call('save', match (true) {
            str_starts_with($field, 'ops__agent') => OpsSettings::GroupAgent,
            str_starts_with($field, 'ops__apm') => OpsSettings::GroupApm,
            str_starts_with($field, 'ops__telemetry') => OpsSettings::GroupTelemetry,
            default => OpsSettings::GroupInfraMode,
        })
        ->assertNotSet('formError', null);

    expect(app(OpsSettings::class)->stored())->toBe([]);
})->with([
    'repo' => ['ops__infra_mode__github__repo', 'not a repo'],
    'sample rate' => ['ops__telemetry__sampling__requests', '2'],
    'cidr' => ['ops__agent__allowed_ips', '10.0.0.0/40'],
    'scope' => ['ops__agent__scopes', 'read, everything'],
    'connection' => ['ops__apm__connection', 'nowhere'],
]);

it('puts the config value back on reset', function () use ($editor): void {
    $editor();
    app(OpsSettings::class)->put(['ops.agent.rate_limit' => 42]);
    // What ApplyOpsSettings does at the start of a request.
    SettingsOverlay::apply(app());

    Livewire::test(Settings::class)
        ->assertSet('inputs.ops__agent__rate_limit', '42')
        ->call('resetKey', 'ops.agent.rate_limit')
        ->assertSet('inputs.ops__agent__rate_limit', '300');

    expect(app(OpsSettings::class)->stored())->toBe([]);
});

it('stores the GitHub token write-only: never in the component, the page or the audit', function () use ($editor, $lastAudit): void {
    $editor();

    $component = Livewire::test(Settings::class)
        ->call('saveToken', 'github_pat_SECRET_VALUE_123')
        ->assertSet('formError', null)
        ->assertSee('Set')
        ->assertDontSee('github_pat_SECRET_VALUE_123');

    expect(app(SettingsStore::class)->get(InfraModeClient::TokenKey))->toBe('github_pat_SECRET_VALUE_123')
        ->and(json_encode($component->snapshot))->not->toContain('github_pat_SECRET_VALUE_123')
        ->and(json_encode($lastAudit()?->details))->not->toContain('github_pat_SECRET_VALUE_123')
        ->and($lastAudit()?->details)->toBe(['changes' => ['infra_mode.github_token' => 'set']]);

    $component->call('clearToken');

    expect(app(SettingsStore::class)->get(InfraModeClient::TokenKey))->toBeNull()
        ->and($lastAudit()?->details)->toBe(['changes' => ['infra_mode.github_token' => 'cleared']]);
});

it('refuses the token without the settings permission', function (): void {
    $user = $this->actingAsVerifiedOperator(['infra_ops.view']);
    $this->steppedUp($user);

    expect(app(SettingsEditor::class)->setToken('github_pat_SECRET_VALUE_123')->status)->toBe(AuditStatus::Refused)
        ->and(app(SettingsStore::class)->get(InfraModeClient::TokenKey))->toBeNull();
});
