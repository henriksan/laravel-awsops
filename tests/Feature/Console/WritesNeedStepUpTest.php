<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache as CacheFacade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Artisan\ArtisanRunStatus;
use LaravelAwsOps\Artisan\RunArtisanCommand;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Aws\AwsAppOperations;
use LaravelAwsOps\Console\HorizonWiring;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Apm\IssueDetail;
use LaravelAwsOps\Filament\Pages\Apps;
use LaravelAwsOps\Filament\Pages\Artisan;
use LaravelAwsOps\Filament\Pages\Cache;
use LaravelAwsOps\Filament\Pages\InfraMode;
use LaravelAwsOps\Filament\Pages\Nodes;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Filament\Pages\Secrets;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Models\ArtisanRun;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\ApmFakes;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\FakeMember;
use LaravelAwsOps\Tests\Support\InfraModeFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use LaravelAwsOps\Tests\Support\NodesFixtures;
use LaravelAwsOps\Tests\Support\SecretsFixtures;
use Livewire\Livewire;

/*
| Every write entry point of the console, with every ability and a passed
| MFA check but no step-up: refused with the step-up message, no side effect
| of any kind, exactly one refused audit row. The same writes once stepped
| up happen exactly once, so the refusals are not vacuous. A write whose
| page is not in ConsolePanelProvider::Pages is skipped (split sprint).
*/

uses(InteractsWithConsole::class);

$everyAbility = ['infra_ops.view', 'infra_ops.operate', 'infra_ops.artisan', 'infra_ops.secrets', 'infra_ops.costs', 'infra_ops.fleet'];

$rhoTask = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001';

/*
 * The AWS writes no refused request may send. GetSecretValue is in
 * AwsAppOperations::WriteOperations too, but it is the Secrets page's read
 * of the hosting app's secret, sent on every render.
 */
$awsWrites = array_values(array_diff(array_merge(...array_values(AwsAppOperations::WriteOperations)), ['GetSecretValue']));

/** The StepUpRequired refusal as the Nodes, Secrets and Infra mode pages notify it. */
$refusedNotification = static fn (): Notification => Notification::make()
    ->title('Refused')
    ->body((new StepUpRequired)->getMessage())
    ->danger()
    ->persistent();

/*
 * Each write: the page that offers it, the audit action, how to attempt it
 * (returns what the refusal assertion needs), how its refusal shows, and
 * how often its side effect happened.
 */
$writes = [
    'Nodes: stop a task' => [
        'page' => Nodes::class,
        'audit' => AuditAction::EcsStopTask,
        'attempt' => static fn () => Livewire::test(Nodes::class)
            ->callAction(TestAction::make('stopTask')->arguments(['service' => 'rho', 'task' => $rhoTask])),
        'effects' => static fn (object $world): int => count($world->aws->calls('StopTask')),
    ],
    'Nodes: restart a service' => [
        'page' => Nodes::class,
        'audit' => AuditAction::EcsRestartService,
        'attempt' => static fn () => Livewire::test(Nodes::class)
            ->callAction(TestAction::make('restartService')->arguments(['service' => 'platform'])),
        'effects' => static fn (object $world): int => count($world->aws->calls('UpdateService')),
    ],
    'Nodes: set the desired count' => [
        'page' => Nodes::class,
        'audit' => AuditAction::EcsSetDesiredCount,
        'attempt' => static fn () => Livewire::test(Nodes::class)
            ->callAction(TestAction::make('setDesired')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8, 'desired' => 1]), ['desired' => 5]),
        'effects' => static fn (object $world): int => count($world->aws->calls('UpdateService')),
    ],
    'Nodes: set min and max' => [
        'page' => Nodes::class,
        'audit' => AuditAction::AutoscalingSetCapacity,
        'attempt' => static fn () => Livewire::test(Nodes::class)
            ->callAction(TestAction::make('editCapacity')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8]), ['min' => 3, 'max' => 12]),
        'effects' => static fn (object $world): int => count($world->aws->calls('RegisterScalableTarget')),
    ],
    'Nodes: change a policy target' => [
        'page' => Nodes::class,
        'audit' => AuditAction::AutoscalingSetPolicyTarget,
        'attempt' => static fn () => Livewire::test(Nodes::class)
            ->callAction(TestAction::make('editPolicyTarget')->arguments(['service' => 'rho', 'policy' => 'rhoaws-cpu', 'target' => 60]), ['target' => '65']),
        'effects' => static fn (object $world): int => count($world->aws->calls('PutScalingPolicy')),
    ],
    'Secrets: set a key' => [
        'page' => Secrets::class,
        'audit' => AuditAction::SecretSet,
        'attempt' => static fn () => Livewire::test(Secrets::class)
            ->set('newKey', 'NEW_KEY')
            ->call('saveValue', 'brand-new-secret-value-9876'),
        'effects' => static fn (object $world): int => count($world->aws->calls('PutSecretValue')),
    ],
    'Secrets: delete a key' => [
        'page' => Secrets::class,
        'audit' => AuditAction::SecretDelete,
        'attempt' => static fn () => Livewire::test(Secrets::class)
            ->callAction(TestAction::make('deleteKey')->arguments(['key' => 'API_TOKEN'])),
        'effects' => static fn (object $world): int => count($world->aws->calls('PutSecretValue')),
    ],
    'Artisan: run a command' => [
        'page' => Artisan::class,
        'audit' => AuditAction::ArtisanRun,
        'attempt' => static fn () => Livewire::test(Artisan::class)
            ->set('commandLine', 'about')
            ->call('run'),
        'refused' => static fn ($page) => $page->assertSet('error', Artisan::StepUpMessage),
        'performed' => static fn ($page) => $page->assertSet('error', null),
        'effects' => static fn (): int => Queue::pushed(RunArtisanCommand::class)->count(),
    ],
    'Artisan: cancel a run' => [
        'page' => Artisan::class,
        'audit' => AuditAction::ArtisanCancel,
        'attempt' => static fn (object $world) => Livewire::test(Artisan::class)->call('cancel', $world->run->id),
        'refused' => static fn ($page) => $page->assertSet('error', Artisan::StepUpMessage),
        'performed' => static fn ($page) => $page->assertSet('error', null),
        'effects' => static fn (object $world): int => ArtisanRun::query()->where('cancel_requested', true)->count(),
    ],
    'Queues: retry a failed job' => [
        'page' => Queues::class,
        'audit' => AuditAction::AppQueueRetry,
        'attempt' => static fn (object $world) => Livewire::test(Queues::class)->call('retryFailedJob', $world->failedJob),
        'effects' => static fn (): int => 1 - count(app('queue.failer')->ids()),
    ],
    'Queues: forget a failed job' => [
        'page' => Queues::class,
        'audit' => AuditAction::AppQueueForget,
        'attempt' => static fn (object $world) => Livewire::test(Queues::class)->call('forgetFailedJob', $world->failedJob),
        'effects' => static fn (): int => 1 - count(app('queue.failer')->ids()),
    ],
    'Cache: forget a key' => [
        'page' => Cache::class,
        'audit' => AuditAction::AppCacheForget,
        'attempt' => static fn () => Livewire::test(Cache::class)->set('forgetKey', 'report:1')->call('forgetCacheKey'),
        'effects' => static fn (): int => CacheFacade::has('report:1') ? 0 : 1,
    ],
    'Infra mode: switch' => [
        'page' => InfraMode::class,
        'audit' => AuditAction::InfraModeSwitch,
        'attempt' => static fn () => Livewire::test(InfraMode::class)
            ->callAction(TestAction::make('switchMode')->arguments(['mode' => 'baseline'])),
        'performed' => static fn ($page) => $page->assertNotified('Switch started'),
        'effects' => static fn (): int => InfraModeFixtures::dispatchesSent(),
    ],
    'Horizon: retry a job' => [
        'page' => Queues::class,
        'audit' => AuditAction::HorizonAction,
        'attempt' => static fn () => test()->postJson('/ops/horizon/api/jobs/retry/0b4b2d2a-6a52-4f0e-9a51-1d5d1e1e1e1e'),
        'refused' => static fn ($response) => $response->assertForbidden()
            ->assertJsonPath('message', 'Unlock Horizon actions on the Queues page first (step-up, five minutes).'),
        'performed' => static fn ($response) => $response->assertOk()->assertJsonPath('retried', true),
        'effects' => static fn (object $world): int => $world->horizonHits->count(),
    ],
    'APM: change an issue status' => [
        'page' => IssueDetail::class,
        'audit' => AuditAction::IssueStatusChanged,
        'attempt' => static fn () => Livewire::withQueryParams(['issue' => 7])->test(IssueDetail::class)->call('setStatus', 'resolved'),
        'refused' => static fn ($page) => $page->assertSet('message', (new StepUpRequired)->getMessage()),
        'performed' => static fn ($page) => $page->assertSet('message', 'Marked resolved.'),
        'effects' => static fn (object $world): int => $world->issueChanges->count(),
    ],
    'Apps: add an app' => [
        'page' => Apps::class,
        'audit' => AuditAction::FleetAppAdded,
        'attempt' => static fn () => Livewire::test(Apps::class)
            ->callAction('addApp', [
                'key' => 'shop',
                'name' => 'Shop',
                'environment' => 'production',
                'base_url' => 'https://shop.test',
                'code' => 'ABCDE-FGHJK',
                'scopes' => ['read'],
            ]),
        'effects' => static fn (): int => OpsApp::query()->where('key', 'shop')->count(),
    ],
    'Apps: edit scopes' => [
        'page' => Apps::class,
        'audit' => AuditAction::FleetAppScopesChanged,
        'attempt' => static fn () => Livewire::test(Apps::class)
            ->callAction(TestAction::make('editScopes')->arguments(['app' => 'portal']), ['scopes' => ['read', 'act:cache']]),
        'effects' => static fn (): int => in_array('act:cache', OpsApp::query()->where('key', 'portal')->first()?->scopes ?? [], true) ? 1 : 0,
    ],
    'Apps: remove an app' => [
        'page' => Apps::class,
        'audit' => AuditAction::FleetAppRemoved,
        'attempt' => static fn () => Livewire::test(Apps::class)
            ->callAction(TestAction::make('removeApp')->arguments(['app' => 'portal'])),
        'effects' => static fn (): int => OpsApp::query()->where('key', 'portal')->exists() ? 0 : 1,
    ],
    'Apps: rotate the console key' => [
        'page' => Apps::class,
        'audit' => AuditAction::FleetConsoleKeyRotated,
        'attempt' => static fn () => Livewire::test(Apps::class)->callAction('rotateConsoleKey'),
        'effects' => static fn (object $world): int => app(AppKeys::class)->current()?->keyId() !== $world->consoleKeyId ? 1 : 0,
    ],
];

/*
 * Boots the console and fakes everything any write could reach: AWS (the
 * hosting app's Nodes and secrets), the queue, processes, GitHub, the APM
 * reads and status write, and the Horizon stand-in route. Signs in an
 * operator with every ability and a passed MFA check, and no step-up.
 */
$world = static function (string $write) use ($everyAbility, $rhoTask): object {
    $test = test();
    $horizon = $write === 'Horizon: retry a job';

    Requirements::detectHorizonUsing(static fn (): bool => $horizon);
    $test->bootConsole();
    Filament::setCurrentPanel('ops');

    $test->useAwsConfig(SecretsFixtures::config());
    $store = SecretsFixtures::store([
        'rhoaws/portal' => ['API_TOKEN' => 'tok-xyz', 'MAIL_HOST' => 'smtp.example.test'],
        'rhoaws/platform' => ['APP_KEY' => 'base64:platform-app-key-value'],
    ]);
    $aws = $test->routeAws([
        'DescribeServices' => ['services' => [
            AwsFixtures::service('rhoaws', 1, 1, 412),
            AwsFixtures::service('rhoaws-platform', 1, 1, 87),
            AwsFixtures::service('rhoaws-platform-ops', 1, 1, 12),
            AwsFixtures::service('rhoaws-portal', 1, 1, 3),
        ]],
        'ListTasks' => static fn (array $args): array => ['taskArns' => $args['serviceName'] === 'rhoaws' ? ["arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/{$rhoTask}"] : []],
        'DescribeTasks' => static fn (array $args): array => ['tasks' => array_map(static fn (string $id): array => AwsFixtures::task('rhoaws', $id, 412, 'rho', 'sha256:aa'), $args['tasks'])],
        ...NodesFixtures::scalingRoutes(),
        'StopTask' => ['task' => []],
        'UpdateService' => ['service' => []],
        'RegisterScalableTarget' => [],
        'PutScalingPolicy' => ['PolicyARN' => 'arn:x'],
        ...SecretsFixtures::routes($store),
        // The Cache page's AWS section (a read).
        'DescribeReplicationGroups' => IsolationFixtures::routes()['DescribeReplicationGroups'],
        'GetMetricData' => IsolationFixtures::routes()['GetMetricData'],
    ]);

    Queue::fake();
    Process::fake();
    Http::preventStrayRequests();
    config(InfraModeFixtures::config());
    InfraModeFixtures::fake();
    app(SettingsStore::class)->set(InfraModeClient::TokenKey, InfraModeFixtures::Token);

    config(['ops.apm.connection' => 'nightowl', 'ops.apm.write_connection' => 'nightowl_writer', 'ops.apm.environments' => ['shop']]);
    $issueChanges = ApmFakes::issues();

    $horizonHits = new ArrayObject;

    if ($horizon) {
        Route::middleware(HorizonWiring::MiddlewareGroup)->prefix('ops/horizon')->group(static function () use ($horizonHits): void {
            Route::post('api/jobs/retry/{id}', static function () use ($horizonHits): array {
                $horizonHits[] = true;

                return ['retried' => true];
            });
        });
    }

    // The fleet: this console's key, two members faked at the HTTP layer, and portal paired.
    $consoleKeyId = app(AppKeys::class)->create()->keyId();
    $memberKey = KeyPair::generate();
    FakeMember::fake('member.test', $memberKey);
    FakeMember::fake('shop.test', KeyPair::generate());
    OpsApp::query()->create([
        'key' => 'portal',
        'name' => 'Portal',
        'base_url' => 'https://member.test',
        'environment' => 'production',
        'agent_public_key' => $memberKey->publicKeyBase64(),
        'agent_key_id' => $memberKey->keyId(),
        'scopes' => ['read'],
        'status' => AppStatus::Trusted,
    ]);

    // This console's own app: one failed job and one cache key.
    Schema::create('failed_jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
    config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs']);
    app()->forgetInstance('queue.failer');
    $failedJob = (string) app('queue.failer')->log('sync', 'default', (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'job' => 'x', 'data' => []]), new RuntimeException('failed'));
    CacheFacade::put('report:1', 'cached');

    $user = $test->actingAsVerifiedOperator($everyAbility);
    $run = ArtisanRun::query()->create(['command_line' => 'about', 'status' => ArtisanRunStatus::Queued]);

    return (object) ['aws' => $aws, 'user' => $user, 'run' => $run, 'issueChanges' => $issueChanges, 'horizonHits' => $horizonHits, 'consoleKeyId' => $consoleKeyId, 'failedJob' => $failedJob];
};

$skipUnregistered = static function (string $page): void {
    if (! in_array($page, ConsolePanelProvider::Pages, true)) {
        test()->markTestSkipped(class_basename($page).' is not registered in this sprint.');
    }
};

$auditRows = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->orderBy('id')->get();

it('refuses the write without a step-up and never performs it', function (string $write) use ($writes, $world, $skipUnregistered, $auditRows, $awsWrites, $refusedNotification): void {
    $spec = $writes[$write];
    $skipUnregistered($spec['page']);
    $world = $world($write);

    $result = $spec['attempt']($world);

    if (isset($spec['refused'])) {
        $spec['refused']($result);
    } else {
        $result->assertNotified($refusedNotification());
    }

    // No side effect of any kind.
    $sentWrites = array_values(array_filter($world->aws->sent, static fn (array $sent): bool => in_array($sent['name'], $awsWrites, true)));

    expect($spec['effects']($world))->toBe(0)
        ->and($sentWrites)->toBe([])
        ->and(InfraModeFixtures::dispatchesSent())->toBe(0)
        ->and($world->issueChanges->getArrayCopy())->toBe([])
        ->and($world->horizonHits->count())->toBe(0)
        ->and(ArtisanRun::query()->count())->toBe(1)
        ->and(ArtisanRun::query()->where('cancel_requested', true)->count())->toBe(0);
    Process::assertNothingRan();
    Queue::assertNothingPushed();

    if ($spec['page'] !== InfraMode::class) {
        // The Infra mode page reads GitHub to render; no other write touches it.
        Http::assertNothingSent();
    }

    // Exactly one audit row for the action, and it is a refusal.
    $rows = $auditRows($spec['audit']);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->status)->toBe(AuditStatus::Refused->value)
        ->and($rows[0]->user_id)->toBe((string) $world->user->getAuthIdentifier());
})->with(array_keys($writes));

it('performs the write once stepped up', function (string $write) use ($writes, $world, $skipUnregistered, $auditRows): void {
    $spec = $writes[$write];
    $skipUnregistered($spec['page']);
    $world = $world($write);
    $this->steppedUp($world->user);

    $result = $spec['attempt']($world);

    if (isset($spec['performed'])) {
        $spec['performed']($result);
    } else {
        $result->assertNotified('Done');
    }

    expect($spec['effects']($world))->toBe(1)
        ->and($auditRows($spec['audit'])->pluck('status')->all())->not->toContain(AuditStatus::Refused->value);
})->with(array_keys($writes));
