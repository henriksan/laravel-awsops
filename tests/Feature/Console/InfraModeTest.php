<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\InfraMode;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\GitHub\InfraModeSwitch;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\InfraModeFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;

// Ported from the platform module's InfraModeTest. The token lives in the
// SettingsStore (infra_mode.github_token); GitHub settings come from
// ops.infra_mode.github, with no default repository.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    config(InfraModeFixtures::config());
    Filament::setCurrentPanel('ops');
    Http::preventStrayRequests();
});

$withToken = static function (): void {
    app(SettingsStore::class)->set(InfraModeClient::TokenKey, InfraModeFixtures::Token);
};

$switcher = static function (bool $freshStepUp = true): User {
    $user = test()->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);

    if ($freshStepUp) {
        test()->steppedUp($user);
    }

    return $user;
};

$switchAudit = static fn (): ?AuditEntry => AuditEntry::query()->where('action', AuditAction::InfraModeSwitch->value)->latest('id')->first();

it('is a console page', function (): void {
    expect(ConsolePanelProvider::Pages)->toContain(InfraMode::class);
});

it('shows the modes side by side: every attribute a row, units, differing rows marked, current column highlighted', function () use ($withToken): void {
    InfraModeFixtures::fake();
    $withToken();
    $this->actingAsVerifiedOperator();

    Livewire::test(InfraMode::class)
        ->assertOk()
        ->assertSeeInOrder(['Normal', 'Baseline', 'Production'])
        ->assertSee(['Web task CPU', 'Web task memory', 'Aurora max capacity', 'Redis node type', 'Aurora reader', 'Mystery dial'])
        ->assertSee(['1 vCPU', '2 vCPU', '4 vCPU', '2 GB', '8 GB', '64 ACU', 'cache.r7g.large'])
        ->assertSeeHtml('data-attribute="web_cpu" data-differs="yes"')
        ->assertSeeHtml('data-attribute="redis_node_type" data-differs="yes"')
        ->assertSeeHtml('data-attribute="aurora_reader" data-differs="no"')
        ->assertSeeHtml('data-attribute="mystery_dial" data-differs="no"')
        ->assertSeeHtml('io-mode-current')
        ->assertSee('Small load, cheapest sizes.');
});

it('shows the current mode and its overrides', function () use ($withToken): void {
    InfraModeFixtures::fake(['mode' => Http::response(InfraModeFixtures::contents("infra_mode = \"production\"\nredis_queue_replicas = 1\nredis_queue_multi_az = false\n"))]);
    $withToken();
    $this->actingAsVerifiedOperator();

    $page = Livewire::test(InfraMode::class)
        ->assertSee('Current mode')
        ->assertSee('Overrides')
        ->assertSee('redis_queue_replicas = 1')
        ->assertSee('redis_queue_multi_az = false');

    expect($page->instance()->currentModeName())->toBe('production');
});

it('says the definitions are not available yet when the modes file is not on the ref', function () use ($withToken): void {
    InfraModeFixtures::fake(['modes' => Http::response(['message' => 'Not Found'], 404)]);
    $withToken();
    $this->actingAsVerifiedOperator();

    Livewire::test(InfraMode::class)
        ->assertOk()
        ->assertSee('Mode definitions not available yet')
        ->assertSee('normal');
});

it('explains where to set the token when there is none, calls nothing and offers no switch', function () use ($switcher, $switchAudit): void {
    Http::fake();
    $switcher();

    Livewire::test(InfraMode::class)
        ->assertSee('No GitHub token')
        ->assertSee(InfraModeClient::TokenKey)
        ->assertDontSee('Platform Settings')
        ->assertDontSee('Switch to');

    Http::assertNothingSent();

    expect(app(InfraModeSwitch::class)->switchTo('baseline'))
        ->status->toBe(AuditStatus::Refused)
        ->message->toBe(InfraModeClient::NoToken)
        ->and($switchAudit())->status->toBe('refused');

    Http::assertNothingSent();
});

it('says infra mode is not configured without a repo or workflow, calling nothing', function (string $missing) use ($withToken, $switcher, $switchAudit): void {
    Http::fake();
    config(InfraModeFixtures::config([$missing => null]));
    $withToken();
    $switcher();

    Livewire::test(InfraMode::class)
        ->assertOk()
        ->assertSee('Not configured')
        ->assertSee(InfraModeClient::NotConfigured)
        ->assertDontSee('Switch to');

    expect(app(InfraModeSwitch::class)->switchTo('baseline'))
        ->status->toBe(AuditStatus::Refused)
        ->message->toBe(InfraModeClient::NotConfigured)
        ->and($switchAudit())->status->toBe('refused');

    Http::assertNothingSent();
})->with(['repo', 'workflow']);

it('ships with no repository or workflow configured', function (): void {
    $config = require dirname(__DIR__, 3).'/config/ops.php';

    expect($config['infra_mode']['github']['repo'])->toBeNull()
        ->and($config['infra_mode']['github']['workflow'])->toBeNull()
        ->and($config['infra_mode']['github']['api_url'])->toBe('https://api.github.com')
        ->and($config['infra_mode']['github']['ref'])->toBe('main');
});

it('refuses a non-https api_url without sending the token', function () use ($withToken, $switcher): void {
    Http::fake();
    config(['ops.infra_mode.github.api_url' => 'http://api.github.com']);
    $withToken();
    $switcher();

    Livewire::test(InfraMode::class)
        ->assertOk()
        ->assertSee(InfraModeClient::NotHttps)
        ->assertDontSee('Switch to');

    expect(app(InfraModeClient::class)->runs())->message->toBe(InfraModeClient::NotHttps)
        ->and(app(InfraModeClient::class)->dispatch('baseline'))->message->toBe(InfraModeClient::NotHttps)
        ->and(app(InfraModeSwitch::class)->switchTo('baseline'))->status->toBe(AuditStatus::Refused);

    Http::assertNothingSent();
});

it('shows the table and runs but no switch to a user with only view', function () use ($withToken, $switchAudit): void {
    InfraModeFixtures::fake();
    $withToken();
    $user = $this->actingAsVerifiedOperator();
    $this->steppedUp($user);

    Livewire::test(InfraMode::class)
        ->assertSee('Workflow runs')
        ->assertSee('Web task CPU')
        ->assertDontSee('Unlock for 5 minutes')
        ->assertActionHidden(TestAction::make('switchMode')->arguments(['mode' => 'baseline']));

    $result = app(InfraModeSwitch::class)->switchTo('baseline');

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($result->message)->toContain('infra_ops.operate')
        ->and(InfraModeFixtures::dispatchesSent())->toBe(0)
        ->and($switchAudit())->status->toBe('refused');
});

it('disables the switch to the current mode and refuses it', function () use ($withToken, $switcher): void {
    InfraModeFixtures::fake();
    $withToken();
    $switcher();

    Livewire::test(InfraMode::class)
        ->assertActionVisible(TestAction::make('switchMode')->arguments(['mode' => 'baseline']))
        ->assertActionEnabled(TestAction::make('switchMode')->arguments(['mode' => 'baseline']))
        ->assertActionDisabled(TestAction::make('switchMode')->arguments(['mode' => 'normal']));

    expect(app(InfraModeSwitch::class)->switchTo('normal'))
        ->status->toBe(AuditStatus::Refused)
        ->message->toContain('current mode')
        ->and(InfraModeFixtures::dispatchesSent())->toBe(0);
});

it('refuses a switch without a fresh step-up, and audits it', function () use ($withToken, $switcher, $switchAudit): void {
    InfraModeFixtures::fake();
    $withToken();
    $switcher();
    $this->travel(StepUp::MaxAgeSeconds + 1)->seconds();

    Livewire::test(InfraMode::class)
        ->assertSee('Unlock for 5 minutes')
        ->callAction(TestAction::make('switchMode')->arguments(['mode' => 'baseline']))
        ->assertNotified('Refused');

    expect(InfraModeFixtures::dispatchesSent())->toBe(0)
        ->and($switchAudit())
        ->status->toBe('refused')
        ->target->toBe('baseline')
        ->and($switchAudit()->details['refusal'])->toContain('step-up');
});

it('refuses a mode that does not exist', function () use ($withToken, $switcher, $switchAudit): void {
    InfraModeFixtures::fake();
    $withToken();
    $switcher();

    expect(app(InfraModeSwitch::class)->switchTo('ludicrous'))
        ->status->toBe(AuditStatus::Refused)
        ->message->toBe('There is no infra mode ludicrous.')
        ->and(InfraModeFixtures::dispatchesSent())->toBe(0)
        ->and($switchAudit())->status->toBe('refused');
});

it('lists what changes and the notes in the confirmation', function () use ($withToken, $switcher): void {
    InfraModeFixtures::fake(['mode' => Http::response(InfraModeFixtures::contents("infra_mode = \"production\"\n"))]);
    $withToken();
    $switcher();

    $html = (string) Livewire::test(InfraMode::class)->instance()->confirmation('normal');

    expect($html)->toContain('Web task CPU: 4 vCPU → 1 vCPU')
        ->toContain('Redis node type: cache.r7g.large → cache.t4g.small')
        ->not->toContain('Mystery dial')
        ->toContain(e(InfraMode::RestartNote))
        ->toContain(e(InfraMode::RedisNote))
        ->toContain(e(InfraMode::LeaveProductionNote));
});

it('leaves out the notes that do not apply', function () use ($withToken, $switcher): void {
    InfraModeFixtures::fake();
    $withToken();
    $switcher();

    $html = (string) Livewire::test(InfraMode::class)->instance()->confirmation('baseline');

    expect($html)->toContain('Web task CPU: 1 vCPU → 2 vCPU')
        ->toContain(e(InfraMode::RestartNote))
        ->not->toContain(e(InfraMode::RedisNote))
        ->not->toContain(e(InfraMode::LeaveProductionNote));
});

it('starts the workflow on the ref with the mode, with the token and API version, audited pending then succeeded', function () use ($withToken, $switcher, $switchAudit): void {
    $pendingAtCall = null;
    InfraModeFixtures::fake(['dispatch' => function () use (&$pendingAtCall, $switchAudit) {
        $pendingAtCall = $switchAudit()?->status;

        return Http::response(null, 204);
    }]);
    $withToken();
    $user = $switcher();

    Livewire::test(InfraMode::class)
        ->assertSee('Unlocked')
        ->callAction(TestAction::make('switchMode')->arguments(['mode' => 'baseline']))
        ->assertNotified('Switch started')
        ->assertSet('switchStartedAt', fn (?int $at): bool => $at !== null && abs($at - now()->getTimestamp()) <= 5)
        ->assertSeeHtml('wire:poll.15s');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === InfraModeFixtures::ApiRepo.'/actions/workflows/'.InfraModeFixtures::Workflow.'/dispatches'
        && $request->data() === ['ref' => 'main', 'inputs' => ['mode' => 'baseline']]
        && $request->hasHeader('Authorization', 'Bearer '.InfraModeFixtures::Token)
        && $request->hasHeader('X-GitHub-Api-Version', '2022-11-28'));

    $entry = $switchAudit();

    expect(InfraModeFixtures::dispatchesSent())->toBe(1)
        ->and($pendingAtCall)->toBe('pending')
        ->and($entry)
        ->status->toBe('succeeded')
        ->target->toBe('baseline')
        ->user_id->toBe((string) $user->getAuthIdentifier())
        ->step_up_method->toBe('totp')
        ->and($entry->details)->toBe(['mode' => 'baseline', 'from' => 'normal'])
        ->and($entry->finished_at)->not->toBeNull();
});

it('fails soft on GitHub errors, with a message that says what to fix', function (int $status, string $expected) use ($withToken, $switcher, $switchAudit): void {
    InfraModeFixtures::fake(['dispatch' => Http::response(['message' => 'Unexpected inputs provided: ["mode"]'], $status)]);
    $withToken();
    $switcher();

    Livewire::test(InfraMode::class)
        ->callAction(TestAction::make('switchMode')->arguments(['mode' => 'production']))
        ->assertNotified('Failed');

    expect($switchAudit())->status->toBe('failed')
        ->and(app(InfraModeSwitch::class)->switchTo('production'))
        ->status->toBe(AuditStatus::Failed)
        ->message->toContain($expected)
        ->not->toContain(InfraModeFixtures::Token);
})->with([
    '401' => [401, 'refused the token (401)'],
    '403' => [403, 'Actions read/write'],
    '404' => [404, '(404)'],
    '422' => [422, 'Unexpected inputs provided'],
    '500' => [500, 'GitHub answered 500'],
]);

it('shows a read error instead of failing', function () use ($withToken, $switcher): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));
    $withToken();
    $switcher();

    Livewire::test(InfraMode::class)
        ->assertOk()
        ->assertSee('GitHub could not be reached')
        ->assertDontSee('Switch to');
});

it('shows read errors GitHub answered, and a modes file it cannot read, without failing', function () use ($withToken, $switcher): void {
    InfraModeFixtures::fake([
        'modes' => Http::response(InfraModeFixtures::contents('{nope')),
        'mode' => Http::response(['message' => 'Bad credentials'], 401),
        'runs' => Http::response(['message' => 'Resource not accessible by personal access token'], 403),
    ]);
    $withToken();
    $switcher();

    Livewire::test(InfraMode::class)
        ->assertOk()
        ->assertSee('infra-modes.json is not a JSON object keyed by mode name.')
        ->assertSee('GitHub refused the token (401)')
        ->assertSee('Resource not accessible by personal access token')
        ->assertDontSee('Switch to');
});

it('shows the latest runs and polls only while one is running', function () use ($withToken): void {
    InfraModeFixtures::fake(['runs' => Http::response(['workflow_runs' => [InfraModeFixtures::run(['id' => 102, 'status' => 'in_progress', 'conclusion' => null]), InfraModeFixtures::run()]])]);
    $withToken();
    $this->actingAsVerifiedOperator();

    Livewire::test(InfraMode::class)
        ->assertSee('in progress')
        ->assertSee('success')
        ->assertSee('by octo-operator')
        ->assertSeeHtml('https://github.com/acme/infra/actions/runs/101')
        ->assertSeeHtml('wire:poll.15s');
});

it('does not poll when every run has finished', function () use ($withToken): void {
    InfraModeFixtures::fake();
    $withToken();
    $this->actingAsVerifiedOperator();

    Livewire::test(InfraMode::class)
        ->assertSee('success')
        ->assertDontSeeHtml('wire:poll.15s');
});

it('shows when the token expires, as GitHub says', function () use ($withToken): void {
    InfraModeFixtures::fake();
    $withToken();
    $this->actingAsVerifiedOperator();

    Livewire::test(InfraMode::class)
        ->assertSee('GitHub token expires')
        ->assertSee('Feb 1, 2027');
});

it('never puts the token in the page, the component state, the audit or the log', function () use ($withToken, $switcher): void {
    InfraModeFixtures::fake(['dispatch' => Http::response(['message' => 'Bad credentials'], 401)]);
    $withToken();
    $switcher();
    $logged = [];
    Log::spy()->shouldReceive('log', 'error', 'warning', 'info', 'debug', 'notice', 'critical', 'alert', 'emergency')
        ->andReturnUsing(function (...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments);
        });

    $page = Livewire::test(InfraMode::class)
        ->callAction(TestAction::make('switchMode')->arguments(['mode' => 'baseline']))
        ->assertNotified('Failed');

    expect($page->html())->not->toContain(InfraModeFixtures::Token)
        ->and((string) json_encode($page->snapshot))->not->toContain(InfraModeFixtures::Token)
        ->and((string) AuditEntry::query()->get()->toJson())->not->toContain(InfraModeFixtures::Token)
        ->and(AuditEntry::query()->where('action', AuditAction::InfraModeSwitch->value)->count())->toBe(1)
        ->and(implode("\n", $logged))->not->toContain(InfraModeFixtures::Token)
        ->and((string) DB::table('ops_settings')->where('key', InfraModeClient::TokenKey)->value('value'))->not->toContain(InfraModeFixtures::Token);

    // The expiry is cached under a hash of the token, never the token.
    expect(cache()->has('ops:infra-mode:token-expiry:'.substr(hash('sha256', InfraModeFixtures::Token), 0, 16)))->toBeTrue();
});

it('reads the infra repository only from OPS_GITHUB_REPO', function (): void {
    $root = dirname(__DIR__, 3);
    $config = (string) file_get_contents($root.'/config/ops.php');

    expect(env('OPS_GITHUB_REPO'))->toBeNull()
        ->and((require $root.'/config/ops.php')['infra_mode']['github']['repo'])->toBeNull()
        ->and($config)->toContain("'repo' => env('OPS_GITHUB_REPO')");

    foreach (glob($root.'/src/GitHub/*.php') ?: [] as $file) {
        expect((string) file_get_contents($file))->not->toMatch('#github\.com/[\w.-]+/[\w.-]+#');
    }
});
