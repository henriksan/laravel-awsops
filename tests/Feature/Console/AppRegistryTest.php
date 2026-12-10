<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Fleet\AppRegistry;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Fleet\NewApp;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->console = $this->bootFleet();
    $this->m = $this->member('member.test');
    $this->user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);
    $this->steppedUp($this->user);
    $this->registry = app(AppRegistry::class);
});

$newApp = static fn (array $overrides = []): NewApp => NewApp::fromInput([
    'key' => 'portal',
    'name' => 'Portal',
    'environment' => 'production',
    'base_url' => 'https://member.test',
    'scopes' => ['read'],
    ...$overrides,
]);

$rows = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->orderBy('id')->get();

$fleetRows = static fn (): int => AuditEntry::query()->where('action', 'like', 'fleet.%')->count();

it('pairs an app end to end and pins the member\'s key', function () use ($newApp): void {
    $result = $this->registry->add($newApp(), $this->m->issueCode());

    expect($result->status)->toBe(AuditStatus::Succeeded);

    $row = OpsApp::query()->where('key', 'portal')->sole();
    $memberKey = $this->m->key();

    expect($row->agent_key_id)->toBe($memberKey->keyId())
        ->and($row->agent_public_key)->toBe($memberKey->publicKeyBase64())
        ->and($row->status)->toBe(AppStatus::Trusted)
        ->and($row->scopes)->toBe(['read'])
        ->and($row->base_url)->toBe('https://member.test')
        ->and($row->last_seen_at)->not->toBeNull()
        ->and($row->created_by)->toBe(app(Operators::class)->displayName($this->user))
        ->and($row->updated_by)->toBe($row->created_by)
        ->and($this->m->paired()->find($this->console->keyId()))->not->toBeNull()
        ->and($result->message)->toContain($memberKey->keyId())
        ->and($result->message)->toContain($this->console->keyId());
});

it('audits the pairing on both sides', function () use ($newApp, $rows): void {
    $this->registry->add($newApp(), $this->m->issueCode());

    $added = $rows(AuditAction::FleetAppAdded);
    expect($added)->toHaveCount(1)
        ->and($added[0]->status)->toBe('succeeded')
        ->and($added[0]->finished_at)->not->toBeNull()
        ->and($added[0]->step_up_method)->toBe('totp')
        ->and($added[0]->target)->toBe('portal')
        ->and($added[0]->user_id)->toBe((string) $this->user->getAuthIdentifier())
        ->and($added[0]->details['console_key_id'])->toBe($this->console->keyId())
        ->and($added[0]->details['scopes'])->toBe(['read']);

    $paired = $rows(AuditAction::AgentPaired);
    expect($paired)->toHaveCount(1)
        ->and($paired[0]->user_id)->toBe('agent:'.substr($this->console->keyId(), 0, 32))
        ->and($paired[0]->user_email)->toBe(app(Operators::class)->displayName($this->user));
});

it('refuses a wrong, expired or reused code without storing anything', function () use ($newApp, $rows): void {
    $refusedMessage = 'The app refused the pairing code: it is wrong, expired or already used. Run php artisan ops:pair there for a new one.';

    // Wrong code.
    $this->m->issueCode();
    $wrong = $this->registry->add($newApp(), 'ZZZZZ-ZZZZZ');
    expect($wrong->status)->toBe(AuditStatus::Failed)
        ->and($wrong->message)->toBe($refusedMessage)
        ->and(OpsApp::query()->count())->toBe(0);

    // Expired code.
    $code = $this->m->issueCode();
    $this->travel(601)->seconds();
    $this->steppedUp($this->user);
    $expired = $this->registry->add($newApp(), $code);
    expect($expired->status)->toBe(AuditStatus::Failed)
        ->and($expired->message)->toBe($refusedMessage)
        ->and(OpsApp::query()->count())->toBe(0);

    // Reused code: the first add uses it, the second (another key) is refused.
    $code = $this->m->issueCode();
    expect($this->registry->add($newApp(), $code)->status)->toBe(AuditStatus::Succeeded);
    $reused = $this->registry->add($newApp(['key' => 'portal2']), $code);
    expect($reused->status)->toBe(AuditStatus::Failed)
        ->and($reused->message)->toBe($refusedMessage)
        ->and(OpsApp::query()->pluck('key')->all())->toBe(['portal']);

    $added = $rows(AuditAction::FleetAppAdded);
    expect($added->pluck('status')->all())->toBe(['failed', 'failed', 'succeeded', 'failed'])
        ->and($rows(AuditAction::AgentPairRefused)->count())->toBeGreaterThanOrEqual(3);
});

it('refuses plain http outside the local environment and sends nothing', function () use ($newApp, $rows): void {
    try {
        foreach (['testing', 'production'] as $environment) {
            $this->app->detectEnvironment(static fn (): string => $environment);
            expect(app()->environment())->toBe($environment);

            $result = $this->registry->add($newApp(['base_url' => 'http://member.test']), $this->m->issueCode());

            expect($result->status)->toBe(AuditStatus::Refused)
                ->and($result->message)->toBe("Plain http is allowed only in the local environment; use the app's https URL.");
        }
    } finally {
        // Teardown migrations would ask for confirmation in production.
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }

    Http::assertNothingSent();
    expect($rows(AuditAction::FleetAppAdded)->pluck('status')->all())->toBe(['refused', 'refused']);
});

it('pairs over plain http in the local environment', function () use ($newApp): void {
    $this->app->detectEnvironment(static fn (): string => 'local');

    try {
        $result = $this->registry->add($newApp(['base_url' => 'http://member.test']), $this->m->issueCode());
    } finally {
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and(OpsApp::query()->where('key', 'portal')->value('base_url'))->toBe('http://member.test');
});

it('refuses invalid input before step-up and sends nothing', function () use ($newApp, $rows): void {
    $this->registerApp($this->member('existing.test'), 'existing');
    $code = $this->m->issueCode();

    $cases = [
        [['key' => 'self'], $code, 'self is this console; choose another key.'],
        [['key' => 'Bad Key'], $code, 'An app key is lower-case letters, digits, - and _, at most 40 characters.'],
        [['key' => 'existing'], $code, 'There is already an app existing.'],
        [['base_url' => 'https://user:pass@member.test'], $code, 'The app URL must not contain a user or password.'],
        [['base_url' => 'https://admin:hunter2@member.test'], $code, 'The app URL must not contain a user or password.'],
        [['base_url' => 'admin:hunter2@member.test'], $code, 'The app URL must be an absolute https URL with a host.'],
        [['base_url' => 'https://admin:Xy/9+hunter2@member.test'], $code, 'The app URL must be an absolute https URL with a host.'],
        [['base_url' => 'https://admin:hun?ter2@member.test'], $code, 'The app URL must be an absolute https URL with a host.'],
        [['base_url' => 'https:/admin:hunter2@member.test'], $code, 'The app URL must be an absolute https URL with a host.'],
        [['base_url' => 'https://member.test/?a=1'], $code, 'The app URL must not have a query or fragment.'],
        [['aws_role_arn' => 'arn:aws:iam::12:user/x'], $code, 'The role ARN must be an IAM role ARN (arn:aws:iam::<account>:role/<name>).'],
        [[], 'ABCDE-FGHJ', 'A pairing code is the 10 letters and digits php artisan ops:pair printed.'],
    ];

    foreach ($cases as [$overrides, $typed, $message]) {
        $result = $this->registry->add($newApp($overrides), $typed);

        expect($result->status)->toBe(AuditStatus::Refused)
            ->and($result->message)->toBe($message);
    }

    Http::assertNothingSent();

    $refused = $rows(AuditAction::FleetAppAdded);
    expect($refused)->toHaveCount(count($cases))
        ->and($refused->pluck('status')->unique()->all())->toBe(['refused']);

    foreach ($refused as $row) {
        $raw = (string) json_encode($row->getAttributes());
        expect($raw)->not->toContain($code)
            ->not->toContain((string) PairingCodes::normalize($code))
            ->not->toContain('ABCDE-FGHJ')
            ->not->toContain('hunter2')
            ->not->toContain('hun')
            ->not->toContain('admin')
            ->not->toContain('user:pass');
    }

    $stripped = $refused->map(fn ($row) => $row->details['base_url'] ?? null)->all();
    expect(array_slice($stripped, 3, 6))->toBe(array_fill(0, 6, 'member.test'))
        ->and($stripped[9])->toBe('https://member.test');
});

it('refuses a URL that is this console itself', function () use ($newApp): void {
    $self = $this->member('self.test');
    $self->settings->set(AppKeys::SettingKey, $this->console->exportSecretKey());

    $result = $this->registry->add($newApp(['base_url' => 'https://self.test']), $self->issueCode());

    expect($result->status)->toBe(AuditStatus::Failed)
        ->and($result->message)->toBe("That URL answers with this console's own key: it is this console, already listed as self.")
        ->and(OpsApp::query()->count())->toBe(0);
});

it('refuses a member already registered under another key', function () use ($newApp): void {
    $this->registerApp($this->m, 'portal');

    $result = $this->registry->add($newApp(['key' => 'portal2']), $this->m->issueCode());

    expect($result->status)->toBe(AuditStatus::Failed)
        ->and($result->message)->toBe('That app is already registered as portal.')
        ->and(OpsApp::query()->count())->toBe(1);
});

it('refuses without a step-up, and without the Fleet permission', function () use ($newApp, $rows): void {
    $this->withSession([StepUp::SessionKey => null]);

    $noStepUp = $this->registry->add($newApp(), $this->m->issueCode());

    expect($noStepUp->status)->toBe(AuditStatus::Refused)
        ->and($noStepUp->message)->toBe((new StepUpRequired)->getMessage());

    $first = $rows(AuditAction::FleetAppAdded);
    expect($first)->toHaveCount(1)
        ->and($first[0]->status)->toBe('refused')
        ->and($first[0]->user_id)->toBe((string) $this->user->getAuthIdentifier());

    $viewer = $this->actingAsVerifiedOperator(['infra_ops.view'], email: 'viewer@example.test');
    $this->steppedUp($viewer);

    $noPermission = $this->registry->add($newApp(), $this->m->issueCode());

    expect($noPermission->status)->toBe(AuditStatus::Refused)
        ->and($noPermission->message)->toContain('infra_ops.fleet');

    $all = $rows(AuditAction::FleetAppAdded);
    expect($all)->toHaveCount(2)
        ->and($all[1]->status)->toBe('refused')
        ->and($all[1]->user_id)->toBe((string) $viewer->getAuthIdentifier());

    Http::assertNothingSent();
});

it('refuses when this console has no key', function () use ($newApp): void {
    app(SettingsStore::class)->forget(AppKeys::SettingKey);

    $result = $this->registry->add($newApp(), $this->m->issueCode());

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($result->message)->toContain('run php artisan ops:keys');
    Http::assertNothingSent();
});

it('never stores, audits or logs the code', function () use ($newApp): void {
    $logged = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $codes = [];

    $codes[] = $good = $this->m->issueCode();
    expect($this->registry->add($newApp(), $good)->status)->toBe(AuditStatus::Succeeded);

    $other = $this->member('other.test');
    $codes[] = $other->issueCode();
    $codes[] = $wrong = 'ZZZZZ-ZZZZY';
    expect($this->registry->add($newApp(['key' => 'other', 'base_url' => 'https://other.test']), $wrong)->status)->toBe(AuditStatus::Failed);

    $forms = [];
    foreach ($codes as $code) {
        $forms[] = $code;
        $forms[] = (string) PairingCodes::normalize($code);
    }

    $stored = (string) json_encode([
        DB::table((new AuditEntry)->getTable())->get()->all(),
        DB::table((new OpsApp)->getTable())->get()->all(),
    ]);

    foreach ($forms as $form) {
        expect($stored)->not->toContain($form);

        foreach ($logged as $message) {
            expect($message)->not->toContain($form);
        }
    }
});

it('changes the scopes of an app', function () use ($rows): void {
    $this->registerApp($this->m, 'portal');

    $result = $this->registry->updateScopes('portal', ['read', 'act:cache', 'bogus']);

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and($result->message)->toBe("Scopes of portal: read, act:cache. The app's own ops.agent.scopes still caps them.");

    $row = OpsApp::query()->where('key', 'portal')->sole();
    expect($row->scopes)->toBe(['read', 'act:cache'])
        ->and($row->updated_by)->toBe(app(Operators::class)->displayName($this->user));

    $audit = $rows(AuditAction::FleetAppScopesChanged);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->status)->toBe('succeeded')
        ->and($audit[0]->details['before'])->toBe(['read'])
        ->and($audit[0]->details['after'])->toBe(['read', 'act:cache']);

    Http::assertNothingSent();
});

it('refuses to change the scopes of self or of an unknown app', function () use ($rows): void {
    $this->registerApp($this->m, 'portal');

    $self = $this->registry->updateScopes('self', ['read']);
    $unknown = $this->registry->updateScopes('nobody', ['read']);

    expect($self->status)->toBe(AuditStatus::Refused)
        ->and($unknown->status)->toBe(AuditStatus::Refused)
        ->and($unknown->message)->toBe('There is no app nobody.')
        ->and(OpsApp::query()->where('key', 'portal')->sole()->scopes)->toBe(['read'])
        ->and($rows(AuditAction::FleetAppScopesChanged)->pluck('status')->all())->toBe(['refused', 'refused']);

    Http::assertNothingSent();
});

it('removes an app and unpairs it on the member', function () use ($rows): void {
    $this->registerApp($this->m, 'portal');

    $result = $this->registry->remove('portal');

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and($result->message)->toBe('Removed portal; the app no longer trusts this console.')
        ->and(OpsApp::query()->count())->toBe(0)
        ->and($this->m->paired()->all())->toBe([]);

    try {
        app(AgentClient::class)->send('https://member.test', $this->m->key()->publicKeyBase64(), 'GET', 'v1/health');
        $this->fail('The member still answered.');
    } catch (UntrustedAgentResponse $e) {
        expect($e->status)->toBe(401);
    }

    $removed = $rows(AuditAction::FleetAppRemoved);
    expect($removed)->toHaveCount(1)
        ->and($removed[0]->status)->toBe('succeeded')
        ->and($removed[0]->details['agent_key_id'])->toBe($this->m->key()->keyId())
        ->and($rows(AuditAction::AgentUnpaired))->toHaveCount(1);
});

it('removes an untrusted or unreachable app from the registry and says how to unpair it there', function (): void {
    $untrusted = $this->registerApp($this->m, 'portal');
    $untrusted->update(['status' => AppStatus::Untrusted]);

    $first = $this->registry->remove('portal');

    expect($first->status)->toBe(AuditStatus::Succeeded)
        ->and($first->message)->toContain('php artisan ops:unpair '.$this->console->keyId())
        ->and(OpsApp::query()->count())->toBe(0);
    Http::assertNothingSent();

    $down = $this->member('down.test');
    $this->registerApp($down, 'down');
    $down->unreachable = true;

    $second = $this->registry->remove('down');

    expect($second->status)->toBe(AuditStatus::Succeeded)
        ->and($second->message)->toContain('php artisan ops:unpair '.$this->console->keyId())
        ->and(OpsApp::query()->count())->toBe(0);
});

it('refuses to remove self', function () use ($rows): void {
    $result = $this->registry->remove('self');

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($rows(AuditAction::FleetAppRemoved)->pluck('status')->all())->toBe(['refused']);
    Http::assertNothingSent();
});

it('lists self first, then the registered apps by key', function (): void {
    $this->registerApp($this->m, 'portal');
    $this->registerApp($this->member('alpha.test'), 'alpha');

    $entries = $this->registry->entries();
    $self = $entries[0];

    expect(array_map(static fn (OpsApp $app): string => $app->key, $entries))->toBe(['self', 'alpha', 'portal'])
        ->and($self->status)->toBe(AppStatus::Local)
        ->and($self->base_url)->toBeNull()
        ->and($self->agent_key_id)->toBe($this->console->keyId())
        ->and($self->exists)->toBeFalse()
        ->and($this->registry->find('self')?->exists)->toBeFalse();
});

it('checks an app\'s health without step-up and without an audit row', function () use ($fleetRows): void {
    $this->registerApp($this->m, 'portal');
    $this->withSession([StepUp::SessionKey => null]);
    $before = $fleetRows();

    $result = $this->registry->check('portal');

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and($result->message)->toBe('portal answered, signed by its pinned key.')
        ->and($fleetRows())->toBe($before)
        ->and(OpsApp::query()->where('key', 'portal')->sole()->last_seen_at)->not->toBeNull()
        ->and($this->registry->check('self')->message)->toBe('This console is local.');
});

it('refuses the keys reserved by the console\'s URLs', function () use ($newApp): void {
    expect($this->registry->problem($newApp(['key' => 'application'])))->toBe("application is reserved by the console's URLs; choose another key.")
        ->and($this->registry->problem($newApp(['key' => 'horizon'])))->toBe("horizon is reserved by the console's URLs; choose another key.")
        ->and($this->registry->problem($newApp(['key' => 'self'])))->toBe(AppRegistry::SelfKeyTaken)
        ->and(OpsApp::ReservedKeys)->toBe(['self', 'application', 'horizon']);
});

it('builds the {app} route pattern from the reserved keys', function (): void {
    $matches = static fn (string $subject): bool => preg_match('#\A'.OpsApp::routeKeyPattern().'#', $subject) === 1
        && preg_match('#\A(?:'.OpsApp::routeKeyPattern().')\z#', explode('/', $subject)[0]) === 1;

    expect(OpsApp::routeKeyPattern())->toBe('(?!(?:application|horizon)/)[a-z0-9][a-z0-9_-]{0,39}');

    foreach (['portal', 'rho_1', 'a'] as $key) {
        expect(preg_match('#\A(?:'.OpsApp::routeKeyPattern().')\z#', $key))->toBe(1, $key);
    }

    foreach (['application/cache', 'horizon/x', 'Bad', '-x'] as $subject) {
        expect($matches($subject))->toBeFalse($subject);
    }
});
