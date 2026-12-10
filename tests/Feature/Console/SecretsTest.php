<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Filament\Pages\Secrets;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Secrets\ManagedSecret;
use LaravelAwsOps\Secrets\SecretEditor;
use LaravelAwsOps\Secrets\SecretSettings;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\AwsRouter;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\SecretsFixtures;
use Livewire\Livewire;

// Ported from the platform module's SecretsTest. The secrets are the
// hosting app's (ops.aws.hosting_app = platform): its settings secrets
// rhoaws/portal and rhoaws/platform. The spatie "adds the permission"
// case is replaced by "follows a renamed secrets ability".

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useAwsConfig(SecretsFixtures::config());
    Filament::setCurrentPanel('ops');
});

$secretOperator = ['infra_ops.view', 'infra_ops.secrets'];

/** Sensitive values: they must never leave the server. */
$mailPassword = 'portal-mail-password-abcd';
$shortToken = 'tok-xyz';
$redisUrl = 'redis://default:redis-pass-QQ@cache.internal:6379';

/** Non-sensitive values: shown in full. */
$mailHost = 'smtp.portal-mail.example';
$appUrl = 'https://portal.rho.test';

$newValue = 'brand-new-secret-value-9876';

$portalValues = static fn (): array => [
    'MAIL_PASSWORD' => $mailPassword,
    'API_TOKEN' => $shortToken,
    'REDIS_URL' => $redisUrl,
    'STRIPE_SECRET' => SECRET,
    'MAIL_HOST' => $mailHost,
    'APP_URL' => $appUrl,
    'PUSHER_APP_ID' => '1234567',
    'EMPTY_ONE' => '',
];

/*
 * The fake store with both of the hosting app's secrets, routed.
 *
 * @return array{0: AwsRouter, 1: ArrayObject}
 */
$portalSecrets = static function (array $extra = []) use ($portalValues): array {
    $store = SecretsFixtures::store([
        'rhoaws/portal' => $portalValues(),
        'rhoaws/platform' => ['APP_KEY' => 'base64:platform-app-key-value'],
    ]);

    return [test()->routeAws([...SecretsFixtures::routes($store), ...$extra]), $store];
};

$operatorWith = static function (bool $stepUp = true, ?array $abilities = null) use ($secretOperator): User {
    $user = test()->actingAsVerifiedOperator($abilities ?? $secretOperator);

    if ($stepUp) {
        test()->steppedUp($user);
    }

    return $user;
};

$secretAudits = static fn (AuditAction $action): array => AuditEntry::query()->where('action', $action->value)->orderBy('id')->get()->all();

/** Every sensitive value of the portal fixture must be absent. */
$expectNoSensitiveValue = static function (string $text) use ($mailPassword, $shortToken): void {
    expect($text)->not->toContain($mailPassword)
        ->not->toContain($shortToken)
        ->not->toContain('redis-pass-QQ')
        ->not->toContain(SECRET)
        ->not->toContain('platform-app-key-value');
};

it('shows non-sensitive values in full and masks sensitive ones, never in the HTML or the Livewire snapshot', function () use ($portalSecrets, $operatorWith, $secretAudits, $expectNoSensitiveValue, $mailHost, $appUrl): void {
    $portalSecrets();
    $operatorWith();

    $page = Livewire::test(Secrets::class)
        ->assertSee('MAIL_PASSWORD')
        ->assertSee('••••abcd')
        ->assertSee('••••_123')
        ->assertSee('(empty)')
        ->assertSee($mailHost)
        ->assertSee($appUrl)
        ->assertSee('1234567')
        ->assertSee('Values of keys that look secret')
        ->assertSeeHtml("Secrets of this console's app:")
        ->assertSee('rhoaws/portal');

    $expectNoSensitiveValue($page->html());
    $expectNoSensitiveValue((string) json_encode($page->snapshot));
    $expectNoSensitiveValue((string) json_encode($page->effects));

    $response = $this->get('/ops/secrets')->assertOk()->assertSee('MAIL_PASSWORD')->assertSee($mailHost);
    $expectNoSensitiveValue((string) $response->getContent());

    expect($secretAudits(AuditAction::ViewSecrets))->not->toBeEmpty()
        ->and($secretAudits(AuditAction::ViewSecrets)[0]->target)->toBe('rhoaws/portal');
});

it('masks by key name and credential URLs, short sensitive values completely', function () use ($portalSecrets, $operatorWith, $mailHost, $appUrl): void {
    $portalSecrets();
    $operatorWith();

    $rows = Livewire::test(Secrets::class)->instance()->rows();

    expect($rows)->toBe([
        'API_TOKEN' => ['display' => '••••', 'sensitive' => true],
        'APP_URL' => ['display' => $appUrl, 'sensitive' => false],
        'EMPTY_ONE' => ['display' => '(empty)', 'sensitive' => false],
        'MAIL_HOST' => ['display' => $mailHost, 'sensitive' => false],
        'MAIL_PASSWORD' => ['display' => '••••abcd', 'sensitive' => true],
        'PUSHER_APP_ID' => ['display' => '1234567', 'sensitive' => false],
        'REDIS_URL' => ['display' => '••••6379', 'sensitive' => true],
        'STRIPE_SECRET' => ['display' => '••••_123', 'sensitive' => true],
    ]);
});

it('searches by key and by non-sensitive value, never by a masked value', function () use ($portalSecrets, $operatorWith): void {
    $portalSecrets();
    $operatorWith();

    $page = Livewire::test(Secrets::class)
        ->set('search', 'mail')
        ->assertSee('MAIL_PASSWORD')
        ->assertSee('MAIL_HOST')
        ->assertDontSee('PUSHER_APP_ID');

    expect(array_keys($page->set('search', 'portal-mail.example')->instance()->rows()))->toBe(['MAIL_HOST'])
        ->and(array_keys($page->set('search', 'rho.test')->instance()->rows()))->toBe(['APP_URL'])
        ->and($page->set('search', 'portal-mail-password')->instance()->rows())->toBe([])
        ->and($page->set('search', 'redis-pass')->instance()->rows())->toBe([])
        ->and($page->set('search', 's3cr3t')->instance()->rows())->toBe([]);
});

it('pre-fills Replace with the current value of a non-sensitive key only', function () use ($portalSecrets, $operatorWith, $expectNoSensitiveValue, $mailHost): void {
    $portalSecrets();
    $operatorWith();

    $page = Livewire::test(Secrets::class)
        ->call('editKey', 'MAIL_HOST')
        ->assertSeeHtml('data-value-field="plain"')
        ->assertSeeHtml('value="'.$mailHost.'"');

    expect($page->instance()->prefillValue())->toBe($mailHost);

    foreach (['MAIL_PASSWORD', 'API_TOKEN', 'REDIS_URL', 'STRIPE_SECRET'] as $key) {
        $page->call('editKey', $key)->assertSeeHtml('data-value-field="secret"')->assertDontSeeHtml('data-value-field="plain"');

        expect($page->instance()->prefillValue())->toBeNull();
        $expectNoSensitiveValue($page->html());
        $expectNoSensitiveValue((string) json_encode($page->snapshot));
    }

    $page->set('newKey', 'NEW_FEATURE_FLAG')->assertSeeHtml('data-value-field="plain"')
        ->set('newKey', 'NEW_API_KEY')->assertSeeHtml('data-value-field="secret"');
});

it('needs the secrets ability to view, and hides the navigation without it', function () use ($portalSecrets): void {
    [$aws] = $portalSecrets();
    $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);

    $this->get('/ops/secrets')->assertForbidden();
    $this->get('/ops/audit')->assertOk()->assertDontSee(url('/ops/secrets'));

    expect(Secrets::canAccess())->toBeFalse()
        ->and(SecretsFixtures::secretsRequests($aws))->toBe(0);
});

it('shows the page and its navigation with the secrets ability', function () use ($portalSecrets, $secretOperator): void {
    $portalSecrets();
    $this->actingAsVerifiedOperator($secretOperator);

    expect(Secrets::canAccess())->toBeTrue();
    $this->get('/ops/secrets')->assertOk();
    $this->get('/ops/audit')->assertOk()->assertSee(url('/ops/secrets'));
});

it('follows a renamed secrets ability', function () use ($portalSecrets, $newValue): void {
    [$aws] = $portalSecrets();
    config()->set('ops.console.permissions.secrets', 'ops.secrets.manage');

    $old = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.secrets']);
    $this->steppedUp($old);

    expect(Secrets::canAccess())->toBeFalse();
    $this->get('/ops/secrets')->assertForbidden();

    $change = app(SecretEditor::class)->set('portal', 'NEW_KEY', $newValue, 'v1-rhoaws/portal');

    expect($change->result->status)->toBe(AuditStatus::Refused)
        ->and($change->result->message)->toContain('ops.secrets.manage')
        ->and($aws->calls('PutSecretValue'))->toBe([]);

    $renamed = $this->actingAsVerifiedOperator(['infra_ops.view', 'ops.secrets.manage'], email: 'renamed@example.test');
    $this->steppedUp($renamed);

    expect(Secrets::canAccess())->toBeTrue();
    $this->get('/ops/secrets')->assertOk();
});

it('adds a key: writes the whole JSON with it, keeps no value, audits without it', function () use ($portalSecrets, $operatorWith, $secretAudits, $portalValues, $newValue): void {
    [$aws, $store] = $portalSecrets();
    $user = $operatorWith();

    $page = Livewire::test(Secrets::class)
        ->set('newKey', 'NEW_KEY')
        ->call('saveValue', $newValue)
        ->assertNotified('Done')
        ->assertSet('newKey', '')
        ->assertSee('Restart rhoaws-portal to apply');

    $put = $aws->calls('PutSecretValue');

    expect($put)->toHaveCount(1)
        ->and($put[0]['SecretId'])->toBe('rhoaws/portal')
        ->and(json_decode($put[0]['SecretString'], true))->toBe([...$portalValues(), 'NEW_KEY' => $newValue])
        ->and((string) json_encode($page->snapshot))->not->toContain($newValue)
        ->and($page->html())->not->toContain($newValue)
        ->and($page->get('loadedVersionId'))->toBe($store['rhoaws/portal']['version']);

    $audit = $secretAudits(AuditAction::SecretSet);

    expect($audit)->toHaveCount(1)
        ->and($audit[0])->status->toBe('succeeded')->target->toBe('rhoaws/portal NEW_KEY')->user_id->toBe((string) $user->id)->step_up_method->toBe('totp')
        ->and($audit[0]->details)->toMatchArray(['secret' => 'rhoaws/portal', 'key' => 'NEW_KEY', 'change' => 'added'])
        ->and((string) json_encode($audit[0]->toArray()))->not->toContain($newValue)->not->toContain('9876');
});

it('replaces a value and leaves the other keys untouched', function () use ($portalSecrets, $operatorWith, $secretAudits, $portalValues, $newValue): void {
    [$aws] = $portalSecrets();
    $operatorWith();

    Livewire::test(Secrets::class)
        ->call('editKey', 'MAIL_PASSWORD')
        ->assertSet('newKey', 'MAIL_PASSWORD')
        ->call('saveValue', $newValue)
        ->assertNotified('Done');

    expect(json_decode($aws->calls('PutSecretValue')[0]['SecretString'], true))->toBe([...$portalValues(), 'MAIL_PASSWORD' => $newValue])
        ->and($secretAudits(AuditAction::SecretSet)[0]->details['change'])->toBe('replaced');
});

it('deletes a key after confirmation', function () use ($portalSecrets, $operatorWith, $secretAudits, $portalValues): void {
    [$aws] = $portalSecrets();
    $operatorWith();

    Livewire::test(Secrets::class)
        ->assertActionExists(TestAction::make('deleteKey')->arguments(['key' => 'API_TOKEN']), fn ($action): bool => $action->isConfirmationRequired())
        ->callAction(TestAction::make('deleteKey')->arguments(['key' => 'API_TOKEN']))
        ->assertNotified('Done');

    expect(json_decode($aws->calls('PutSecretValue')[0]['SecretString'], true))->toBe(array_diff_key($portalValues(), ['API_TOKEN' => true]))
        ->and($secretAudits(AuditAction::SecretDelete)[0])->status->toBe('succeeded')->target->toBe('rhoaws/portal API_TOKEN')
        ->and($secretAudits(AuditAction::SecretDelete)[0]->details)->toMatchArray(['change' => 'deleted']);
});

it('refuses a change when the secret changed since the page loaded', function () use ($portalSecrets, $operatorWith, $secretAudits, $newValue): void {
    [$aws, $store] = $portalSecrets();
    $operatorWith();

    $page = Livewire::test(Secrets::class);

    $store['rhoaws/portal'] = ['version' => 'v-someone-else', 'string' => (string) json_encode(['MAIL_PASSWORD' => 'x'])];

    $page->set('newKey', 'NEW_KEY')
        ->call('saveValue', $newValue)
        ->assertNotified('Refused')
        ->assertSee('Changed meanwhile');

    expect($aws->calls('PutSecretValue'))->toBe([])
        ->and($secretAudits(AuditAction::SecretSet)[0])->status->toBe('refused')
        ->and($secretAudits(AuditAction::SecretSet)[0]->details['refusal'])->toBe(SecretEditor::ConflictMessage)
        ->and($secretAudits(AuditAction::SecretSet)[0]->details['version_current'])->toBe('v-someone-else');

    $page->call('reload')
        ->assertSet('loadedVersionId', 'v-someone-else')
        ->set('newKey', 'NEW_KEY')
        ->call('saveValue', $newValue)
        ->assertNotified('Done');

    expect($aws->calls('PutSecretValue'))->toHaveCount(1);
});

it('validates the key name, and does not record an invalid one', function (string $key) use ($portalSecrets, $operatorWith, $secretAudits, $newValue): void {
    [$aws] = $portalSecrets();
    $operatorWith();

    Livewire::test(Secrets::class)
        ->set('newKey', $key)
        ->call('saveValue', $newValue)
        ->assertNotified('Refused')
        ->assertSee('A key is a capital letter');

    $audit = $secretAudits(AuditAction::SecretSet);

    expect($aws->calls('PutSecretValue'))->toBe([])
        ->and($audit[0])->status->toBe('refused')->target->toBe('rhoaws/portal (invalid)')
        ->and((string) json_encode($audit[0]->toArray()))->not->toContain($newValue);

    if (trim($key) !== '') {
        expect((string) json_encode($audit[0]->toArray()))->not->toContain(trim((string) json_encode(trim($key)), '"'));
    }
})->with([
    'lower case' => 'lower',
    'leading digit' => '1ABC',
    'dash' => 'A-B',
    'space' => 'MAIL HOST',
    'empty' => '',
    'leading underscore' => '_KEY',
    'too long' => str_repeat('A', 129),
    'a pasted value' => 'sk_live_51HxPastedValue',
]);

it('needs a fresh step-up for every change', function () use ($portalSecrets, $operatorWith, $secretAudits, $newValue): void {
    [$aws] = $portalSecrets();
    $operatorWith(stepUp: false);

    Livewire::test(Secrets::class)
        ->assertSee('Unlock for 5 minutes')
        ->assertDontSee('New value')
        ->set('newKey', 'NEW_KEY')
        ->call('saveValue', $newValue)
        ->assertNotified('Refused');

    expect(app(SecretEditor::class)->delete('portal', 'API_TOKEN', 'v1-rhoaws/portal')->result->status)->toBe(AuditStatus::Refused)
        ->and($aws->calls('PutSecretValue'))->toBe([])
        ->and($secretAudits(AuditAction::SecretSet)[0]->details['refusal'])->toContain('step-up')
        ->and($secretAudits(AuditAction::SecretDelete)[0]->status)->toBe('refused');
});

it('refuses changes without the secrets ability, even with a step-up', function () use ($portalSecrets, $operatorWith, $secretAudits, $newValue): void {
    [$aws] = $portalSecrets();
    $operatorWith(abilities: ['infra_ops.view', 'infra_ops.operate']);

    $change = app(SecretEditor::class)->set('portal', 'NEW_KEY', $newValue, 'v1-rhoaws/portal');

    expect($change->result->status)->toBe(AuditStatus::Refused)
        ->and($change->result->message)->toContain('infra_ops.secrets')
        ->and($aws->calls('PutSecretValue'))->toBe([])
        ->and($aws->calls('GetSecretValue'))->toBe([])
        ->and($secretAudits(AuditAction::SecretSet)[0]->status)->toBe('refused');
});

it('reaches only the configured secrets of the hosting app', function () use ($portalSecrets, $operatorWith, $secretAudits, $newValue): void {
    [$aws] = $portalSecrets();
    $operatorWith();

    $change = app(SecretEditor::class)->set('platform-db', 'NEW_KEY', $newValue, null);

    expect($change->result->status)->toBe(AuditStatus::Refused)
        ->and($change->result->message)->toBe(SecretEditor::NotEditable)
        ->and($secretAudits(AuditAction::SecretSet)[0]->target)->toBe('(not allowed) NEW_KEY');

    Livewire::withQueryParams(['secret' => 'rhoaws/platform-db'])->test(Secrets::class)->assertSet('selected', 'portal');

    $config = SecretsFixtures::config();
    $config['apps']['platform']['secrets'] += [
        'db' => ['label' => 'DB', 'secret' => 'rhoaws/platform-db', 'restart_service' => 'platform'],
        'nightowl' => ['label' => 'NightOwl', 'secret' => 'rhoaws/nightowl-db', 'restart_service' => 'platform'],
        'rds' => ['label' => 'RDS', 'secret' => 'rds!cluster-abc', 'restart_service' => 'platform'],
        'database' => ['label' => 'Database', 'secret' => 'rhoaws/database/creds', 'restart_service' => 'platform'],
    ];
    $this->useAwsConfig($config);

    expect(array_map(fn (ManagedSecret $secret): string => $secret->secretId, ManagedSecret::configured(app(AwsApps::class))))
        ->toBe(['portal' => 'rhoaws/portal', 'platform' => 'rhoaws/platform'])
        ->and(app(SecretEditor::class)->set('db', 'NEW_KEY', $newValue, null)->result->message)->toBe(SecretEditor::NotEditable)
        ->and(collect($aws->calls('GetSecretValue'))->pluck('SecretId')->unique()->values()->all())->toBe(['rhoaws/portal'])
        ->and($aws->calls('PutSecretValue'))->toBe([]);
});

it("offers the restart of the secret's restart_service and disables it without operate", function () use ($portalSecrets, $operatorWith): void {
    [$aws] = $portalSecrets();
    $operatorWith();

    Livewire::test(Secrets::class)
        ->assertActionHidden(TestAction::make('restartService'))
        ->call('$set', 'selected', 'platform')
        ->assertSet('selected', 'platform')
        ->assertSee('APP_KEY')
        ->assertDontSee('MAIL_PASSWORD')
        ->set('newKey', 'MAIL_HOST')
        ->call('saveValue', 'smtp.example.com')
        ->assertSee('Restart rhoaws-platform to apply')
        ->assertSee('applies the change on its next deploy')
        ->assertActionVisible(TestAction::make('restartService'))
        ->assertActionDisabled(TestAction::make('restartService'))
        ->assertSee('Restarting needs infra_ops.operate');

    expect($aws->calls('PutSecretValue')[0]['SecretId'])->toBe('rhoaws/platform')
        ->and($aws->calls('UpdateService'))->toBe([]);
});

it('restarts the service through NodeActions after a change', function () use ($portalSecrets, $operatorWith, $secretAudits, $secretOperator, $newValue): void {
    [$aws] = $portalSecrets(['UpdateService' => ['service' => []]]);
    $operatorWith(abilities: [...$secretOperator, 'infra_ops.operate']);

    Livewire::test(Secrets::class)
        ->assertActionHidden(TestAction::make('restartService'))
        ->set('newKey', 'NEW_KEY')
        ->call('saveValue', $newValue)
        ->assertActionEnabled(TestAction::make('restartService'))
        ->callAction(TestAction::make('restartService'))
        ->assertNotified('Done')
        ->assertSet('restartPending', null);

    expect($aws->calls('UpdateService'))->toBe([['cluster' => 'rhoaws', 'service' => 'rhoaws-portal', 'forceNewDeployment' => true]])
        ->and($secretAudits(AuditAction::EcsRestartService)[0])->status->toBe('succeeded')->target->toBe('rhoaws-portal');
});

it('creates the first key of an empty secret', function () use ($operatorWith, $newValue): void {
    $store = SecretsFixtures::store(['rhoaws/platform' => []]);
    $aws = $this->routeAws(SecretsFixtures::routes($store));
    $operatorWith();

    Livewire::test(Secrets::class)
        ->assertSet('selected', 'portal')
        ->assertSee('No keys yet.')
        ->assertSet('loadedVersionId', null)
        ->set('newKey', 'FIRST')
        ->call('saveValue', $newValue)
        ->assertNotified('Done');

    expect($aws->calls('PutSecretValue'))->toHaveCount(1)
        ->and($aws->calls('PutSecretValue')[0]['SecretId'])->toBe('rhoaws/portal')
        ->and(json_decode($aws->calls('PutSecretValue')[0]['SecretString'], true))->toBe(['FIRST' => $newValue]);
});

it('refuses to edit a secret that is not a flat JSON object', function () use ($portalSecrets, $operatorWith, $newValue): void {
    [$aws] = $portalSecrets();
    $aws->route('GetSecretValue', ['VersionId' => 'v1', 'SecretString' => '{"NESTED":{"A":"b"}}']);
    $operatorWith();

    Livewire::test(Secrets::class)->assertSee('not one flat JSON object');

    expect(app(SecretEditor::class)->set('portal', 'NEW_KEY', $newValue, 'v1')->result->status)->toBe(AuditStatus::Refused)
        ->and($aws->calls('PutSecretValue'))->toBe([]);
});

it('throws on serialize and hides values in var_dump of SecretSettings', function (): void {
    $settings = SecretSettings::fromSecretString('v1', null, (string) json_encode(['STRIPE_SECRET' => SECRET, 'MAIL_HOST' => 'smtp.example']));

    expect($settings)->not->toBeNull();

    ob_start();
    var_dump($settings);
    $dump = (string) ob_get_clean();

    expect($dump)->toContain('STRIPE_SECRET')->toContain('MAIL_HOST')->not->toContain(SECRET)->not->toContain('smtp.example')
        ->and(print_r($settings, true))->not->toContain(SECRET)
        ->and(fn () => serialize($settings))->toThrow(LogicException::class, 'never serialized')
        ->and(SecretSettings::mask(SECRET))->toBe('••••_123')
        ->and(SecretSettings::mask('short'))->toBe('••••');
});
