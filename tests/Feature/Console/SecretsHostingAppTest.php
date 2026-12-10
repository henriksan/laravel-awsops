<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\Pages\Nodes;
use LaravelAwsOps\Filament\Pages\Secrets;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Secrets\SecretEditor;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\AwsRouter;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\SecretsFixtures;
use Livewire\Livewire;

// Two apps, each with its own settings secret (AwsAppsFixture::hosted):
// the Secrets page reads and writes the hosting app's (platform) only,
// whichever app the other pages show (ops.console.app).

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useAwsConfig(AwsAppsFixture::hosted('platform'));
    Filament::setCurrentPanel('ops');
});

$platformSecret = 'rhoaws/platform-settings';
$shopSecret = 'shop/settings';

$routeBoth = static function (array $extra = []) use ($platformSecret, $shopSecret): AwsRouter {
    $store = SecretsFixtures::store([
        $platformSecret => ['PLATFORM_FLAG' => 'on', 'PLATFORM_TOKEN' => SECRET],
        $shopSecret => ['SHOP_FLAG' => 'shop-only-value'],
    ]);

    return test()->routeAws([...SecretsFixtures::routes($store), ...$extra]);
};

$secretIdsSent = static fn (AwsRouter $aws): array => array_values(array_unique(array_merge(
    array_column($aws->calls('GetSecretValue'), 'SecretId'),
    array_column($aws->calls('PutSecretValue'), 'SecretId'),
)));

$secretOperator = static function (): void {
    test()->steppedUp(test()->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.secrets']));
};

it('shows only the hosting app\'s secrets while the pages show another app', function () use ($routeBoth, $secretIdsSent, $secretOperator, $platformSecret, $shopSecret): void {
    config()->set('ops.console.app', 'shop');
    $aws = $routeBoth();
    $secretOperator();

    Livewire::test(Secrets::class)
        ->assertSeeHtml("Secrets of this console's app:")
        ->assertSee('platform')
        ->assertSee('PLATFORM_FLAG')
        ->assertSee($platformSecret)
        ->assertDontSee('SHOP_FLAG')
        ->assertDontSee('shop-only-value')
        ->assertDontSee('Shop settings');

    expect($aws->calls('GetSecretValue'))->not->toBeEmpty()
        ->and($secretIdsSent($aws))->toBe([$platformSecret])
        ->and($secretIdsSent($aws))->not->toContain($shopSecret);
});

it("cannot modify another app's secret", function () use ($routeBoth, $secretIdsSent, $secretOperator): void {
    config()->set('ops.console.app', 'shop');
    $aws = $routeBoth();
    $secretOperator();

    $change = app(SecretEditor::class)->set('shop-settings', 'KEY', 'v', null);
    $audit = AuditEntry::query()->where('action', AuditAction::SecretSet->value)->sole();

    expect($change->result->status)->toBe(AuditStatus::Refused)
        ->and($change->result->message)->toBe('That secret is not editable here.')
        ->and($audit->status)->toBe('refused')
        ->and($audit->details['secret'])->toBe('(not allowed)')
        ->and($aws->calls('PutSecretValue'))->toBe([])
        ->and($secretIdsSent($aws))->toBe([]);
});

it('cannot select another app\'s secret from the browser', function () use ($routeBoth, $secretOperator, $shopSecret, $platformSecret): void {
    config()->set('ops.console.app', 'shop');
    $aws = $routeBoth();
    $secretOperator();

    $page = Livewire::test(Secrets::class)
        ->set('selected', 'shop-settings')
        ->assertSet('selected', 'settings')
        ->set('newKey', 'NEW_KEY')
        ->call('saveValue', 'v');

    $page->assertNotified('Done');

    $sent = array_merge(array_column($aws->calls('GetSecretValue'), 'SecretId'), array_column($aws->calls('PutSecretValue'), 'SecretId'));

    expect($sent)->not->toContain($shopSecret)
        ->and(array_column($aws->calls('PutSecretValue'), 'SecretId'))->toBe([$platformSecret]);

    // A Livewire call naming another app's secret directly is refused, and nothing is sent for it.
    $before = count($aws->sent);
    $change = app(SecretEditor::class)->delete('shop-settings', 'SHOP_FLAG', null);

    expect($change->result->status)->toBe(AuditStatus::Refused)
        ->and(count($aws->sent))->toBe($before);
});

it('reads and writes nothing without a hosting app', function () use ($secretOperator): void {
    $config = AwsAppsFixture::hosted();
    unset($config['hosting_app']);
    $this->useAwsConfig($config);
    $aws = $this->routeAws([]);
    $secretOperator();

    Livewire::test(Secrets::class)
        ->assertSee('Not configured')
        ->assertSee('No hosting app is configured (ops.aws.hosting_app).')
        ->assertDontSee('Change a key');

    $change = app(SecretEditor::class)->set('settings', 'KEY', 'v', null);

    expect($change->result->status)->toBe(AuditStatus::Refused)
        ->and(SecretsFixtures::secretsRequests($aws))->toBe(0)
        ->and($aws->sent)->toBe([])
        ->and(AuditEntry::query()->where('action', AuditAction::SecretSet->value)->sole()->status)->toBe('refused');
});

it("uses the console's own credentials, not the hosting app's read role", function () use ($platformSecret): void {
    $config = AwsAppsFixture::hosted();
    $config['apps']['platform']['role_arn'] = 'arn:aws:iam::123456789012:role/platform-ops-read';
    $this->useAwsConfig($config);
    $store = SecretsFixtures::store([$platformSecret => ['PLATFORM_FLAG' => 'on']]);
    $aws = $this->routeAws([
        ...SecretsFixtures::routes($store),
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeServices' => ['services' => []],
        'ListTasks' => ['taskArns' => []],
        'DescribeScalableTargets' => ['ScalableTargets' => []],
        'DescribeScalingPolicies' => ['ScalingPolicies' => []],
    ]);
    test()->steppedUp(test()->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.secrets']));

    $page = Livewire::test(Secrets::class);
    $page->set('newKey', 'NEW_KEY')->call('saveValue', 'v')->assertNotified('Done');

    expect($aws->calls('GetSecretValue'))->not->toBeEmpty()
        ->and($aws->calls('PutSecretValue'))->toHaveCount(1)
        ->and(array_column($aws->sent, 'endpoint'))->not->toContain('sts')
        ->and($aws->calls('AssumeRole'))->toBe([]);

    // Positive control: the Nodes read page for the same app assumes its read role.
    Livewire::test(Nodes::class);

    expect($aws->calls('AssumeRole'))->not->toBeEmpty()
        ->and($aws->calls('AssumeRole')[0]['RoleArn'])->toBe('arn:aws:iam::123456789012:role/platform-ops-read');
});

it("still edits the hosting app's secret while another app is selected", function () use ($routeBoth, $platformSecret): void {
    config()->set('ops.console.app', 'shop');
    $aws = $routeBoth();
    test()->steppedUp(test()->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.secrets']));

    $change = app(SecretEditor::class)->set('settings', 'PLATFORM_FLAG', 'off', 'v1-'.$platformSecret);
    $audit = AuditEntry::query()->where('action', AuditAction::SecretSet->value)->sole();

    expect($change->result->isSucceeded())->toBeTrue()
        ->and(array_column($aws->calls('PutSecretValue'), 'SecretId'))->toBe([$platformSecret])
        ->and(json_decode($aws->calls('PutSecretValue')[0]['SecretString'], true))->toBe(['PLATFORM_FLAG' => 'off', 'PLATFORM_TOKEN' => SECRET])
        ->and($audit->status)->toBe('succeeded')
        ->and($audit->target)->toBe($platformSecret.' PLATFORM_FLAG');
});
