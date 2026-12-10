<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use LaravelAwsOps\Actions\NodeActions;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\Pages\Nodes;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\AwsRouter;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\NodesFixtures;
use Livewire\Livewire;

// Ported from the platform module's NodeActionsTest. The actions act on the
// hosting app (ops.aws.hosting_app = platform here) only, and the page
// offers them only while it shows that app.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useAwsConfig(AwsAppsFixture::hosted());
    Filament::setCurrentPanel('ops');
});

$rhoTask = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001';
$opsTask = 'cccccccccccccccccccccccccccc0001';
$operate = ['infra_ops.view', 'infra_ops.operate'];

/*
 * Routes for the Nodes page: four services, one task each for RHO and ops,
 * no scalable targets; plus whatever $extra adds.
 */
$nodesRoutes = static function (array $extra = []) use ($rhoTask, $opsTask): array {
    $tasks = ['rhoaws' => [$rhoTask], 'rhoaws-platform-ops' => [$opsTask]];

    return [
        'DescribeServices' => ['services' => [
            AwsFixtures::service('rhoaws', 1, 1, 412),
            AwsFixtures::service('rhoaws-platform', 1, 1, 87),
            AwsFixtures::service('rhoaws-platform-ops', 1, 1, 12),
            AwsFixtures::service('rhoaws-portal', 1, 1, 3),
        ]],
        'ListTasks' => fn (array $args): array => ['taskArns' => array_map(fn (string $id): string => "arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/{$id}", $tasks[$args['serviceName']] ?? [])],
        'DescribeTasks' => fn (array $args): array => ['tasks' => array_map(fn (string $id): array => AwsFixtures::task('rhoaws', $id, 412, 'rho', 'sha256:aa'), $args['tasks'])],
        'DescribeScalableTargets' => ['ScalableTargets' => []],
        'DescribeScalingPolicies' => ['ScalingPolicies' => []],
        ...$extra,
    ];
};

$nodeAudit = static fn (AuditAction $action): ?AuditEntry => AuditEntry::query()->where('action', $action->value)->latest('id')->first();

$writesSent = static fn (AwsRouter $aws): int => count($aws->calls('StopTask')) + count($aws->calls('UpdateService'))
    + count($aws->calls('RegisterScalableTarget')) + count($aws->calls('PutScalingPolicy'));

it('hides the actions from an operator without operate, and refuses them', function () use ($nodesRoutes, $nodeAudit, $writesSent, $rhoTask): void {
    $aws = $this->routeAws($nodesRoutes());
    $user = $this->actingAsVerifiedOperator();
    $this->steppedUp($user);

    Livewire::test(Nodes::class)
        ->assertDontSee(['Unlock for 5 minutes', 'Node actions'])
        ->assertActionHidden(TestAction::make('stopTask')->arguments(['service' => 'rho', 'task' => $rhoTask]))
        ->assertActionHidden(TestAction::make('restartService')->arguments(['service' => 'rho']));

    $result = app(NodeActions::class)->stopServiceTask('rho', $rhoTask);

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($result->message)->toContain('infra_ops.operate')
        ->and($writesSent($aws))->toBe(0)
        ->and($nodeAudit(AuditAction::EcsStopTask))->status->toBe('refused');
});

it('refuses a stop without a fresh step-up, and audits it', function () use ($nodesRoutes, $nodeAudit, $writesSent, $rhoTask, $operate): void {
    $aws = $this->routeAws($nodesRoutes());
    $user = $this->actingAsVerifiedOperator($operate);
    $this->steppedUp($user);
    $this->travel(StepUp::MaxAgeSeconds + 1)->seconds();

    Livewire::test(Nodes::class)
        ->assertSee('Unlock for 5 minutes')
        ->callAction(TestAction::make('stopTask')->arguments(['service' => 'rho', 'task' => $rhoTask]))
        ->assertNotified('Refused');

    expect($writesSent($aws))->toBe(0)
        ->and($nodeAudit(AuditAction::EcsStopTask))
        ->status->toBe('refused')
        ->target->toBe('rhoaws/'.$rhoTask)
        ->and($nodeAudit(AuditAction::EcsStopTask)?->details['refusal'])->toContain('step-up');
});

it('stops a task with the operator in the reason, audited pending then succeeded', function () use ($nodesRoutes, $nodeAudit, $rhoTask, $operate): void {
    $user = $this->actingAsVerifiedOperator($operate);
    $this->steppedUp($user);
    $pendingAtCall = null;
    $aws = $this->routeAws($nodesRoutes([
        'StopTask' => function (array $args) use (&$pendingAtCall, $nodeAudit): array {
            $pendingAtCall = $nodeAudit(AuditAction::EcsStopTask)?->status;

            return ['task' => []];
        },
    ]));

    Livewire::test(Nodes::class)
        ->assertSee('Unlocked')
        ->callAction(TestAction::make('stopTask')->arguments(['service' => 'rho', 'task' => $rhoTask]))
        ->assertNotified('Done');

    expect($aws->calls('StopTask'))->toBe([[
        'cluster' => 'rhoaws',
        'task' => $rhoTask,
        'reason' => 'Stopped from the ops console by Ada Operator',
    ]])
        ->and($pendingAtCall)->toBe('pending')
        ->and($nodeAudit(AuditAction::EcsStopTask))
        ->status->toBe('succeeded')
        ->step_up_method->toBe('totp')
        ->user_id->toBe((string) $user->id)
        ->finished_at->not->toBeNull();
});

it('restarts a service with a forced new deployment', function () use ($nodesRoutes, $nodeAudit, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes(['UpdateService' => ['service' => []]]));

    Livewire::test(Nodes::class)
        ->callAction(TestAction::make('restartService')->arguments(['service' => 'platform']))
        ->assertNotified('Done');

    expect($aws->calls('UpdateService'))->toBe([['cluster' => 'rhoaws', 'service' => 'rhoaws-platform', 'forceNewDeployment' => true]])
        ->and($nodeAudit(AuditAction::EcsRestartService))->status->toBe('succeeded')->target->toBe('rhoaws-platform');
});

it("shows the actions on the console's own service disabled, and refuses them", function () use ($nodesRoutes, $writesSent, $opsTask, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes());

    Livewire::test(Nodes::class)
        ->assertActionDisabled(TestAction::make('stopTask')->arguments(['service' => 'platform-ops', 'task' => $opsTask]))
        ->assertActionDisabled(TestAction::make('restartService')->arguments(['service' => 'platform-ops']))
        ->assertActionEnabled(TestAction::make('restartService')->arguments(['service' => 'rho']))
        ->assertSee('Not from here: the console runs on this service.');

    $stop = app(NodeActions::class)->stopServiceTask('platform-ops', $opsTask);
    $restart = app(NodeActions::class)->restartService('platform-ops');

    expect($stop->status)->toBe(AuditStatus::Refused)
        ->and($stop->message)->toBe(NodeActions::SelfRefusal)
        ->and($restart->status)->toBe(AuditStatus::Refused)
        ->and($writesSent($aws))->toBe(0)
        ->and(AuditEntry::query()->where('status', 'refused')->count())->toBe(2);
});

it('refuses a task that is not running in the named service, or not a task id', function (string $task) use ($nodesRoutes, $nodeAudit, $writesSent, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes());

    $result = app(NodeActions::class)->stopServiceTask('platform', $task);

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($writesSent($aws))->toBe(0)
        ->and($nodeAudit(AuditAction::EcsStopTask))->status->toBe('refused');
})->with([
    'a task of another service' => ['aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001'],
    'not a task id' => ['../../x'],
]);

it('refuses an unknown service, and a service of another app', function () use ($nodesRoutes, $writesSent, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes());

    $unknown = app(NodeActions::class)->restartService('nope');
    // "web" is a service key of shop, not of the hosting app.
    $foreign = app(NodeActions::class)->restartService('web');

    expect($unknown->status)->toBe(AuditStatus::Refused)
        ->and($foreign->status)->toBe(AuditStatus::Refused)
        ->and($foreign->message)->toBe('Unknown service web.')
        ->and($writesSent($aws))->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::EcsRestartService->value)->where('status', 'refused')->count())->toBe(2);
});

it('shows "Not permitted" when the task role may not stop tasks, and audits a failure', function () use ($nodesRoutes, $nodeAudit, $rhoTask, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $this->routeAws($nodesRoutes(['StopTask' => AwsFixtures::denied('StopTask')]));

    $result = app(NodeActions::class)->stopServiceTask('rho', $rhoTask);

    expect($result->status)->toBe(AuditStatus::Failed)
        ->and($result->message)->toContain('Not permitted')->toContain('ecs:StopTask')
        ->and($nodeAudit(AuditAction::EcsStopTask))->status->toBe('failed')->finished_at->not->toBeNull();
});

it('unlocks the actions with an authenticator code on the Nodes page', function () use ($nodesRoutes, $operate): void {
    $this->routeAws($nodesRoutes());
    /** @var User $user */
    $user = $this->actingAsVerifiedOperator($operate);

    Livewire::test(Nodes::class)
        ->assertSee('Unlock for 5 minutes')
        ->set('stepUpCode', '000000')->call('confirmStepUp')->assertSet('stepUpError', 'That code is not right.')
        ->set('stepUpCode', $this->currentTotpCode($user))->call('confirmStepUp')->assertSet('stepUpError', null)
        ->assertSee('Unlocked');

    expect(app(StepUp::class)->isFresh($user))->toBeTrue();
});

it('shows min, max, desired and the target tracking policies of each scaled service, read only without operate', function () use ($nodesRoutes): void {
    $this->routeAws($nodesRoutes(NodesFixtures::scalingRoutes()));
    $this->actingAsVerifiedOperator();

    Livewire::test(Nodes::class)
        ->assertSee(['Autoscaling', 'Min', 'rhoaws-cpu', 'ECSServiceAverageCPUUtilization', 'rhoaws-requests', 'ALBRequestCountPerTarget', '300 s', '60 s', Nodes::ScalingNote])
        ->assertDontSee(['Edit min/max', 'Set desired now', 'Edit target'])
        ->assertActionHidden(TestAction::make('editCapacity')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8]))
        ->assertActionHidden(TestAction::make('editPolicyTarget')->arguments(['service' => 'rho', 'policy' => 'rhoaws-cpu', 'target' => 60]))
        ->assertActionHidden(TestAction::make('setDesired')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8, 'desired' => 1]));
});

it('sets min and max with RegisterScalableTarget, audited', function () use ($nodesRoutes, $nodeAudit, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes([...NodesFixtures::scalingRoutes(), 'RegisterScalableTarget' => []]));

    Livewire::test(Nodes::class)
        ->assertSee(['Edit min/max', 'Set desired now', 'Edit target'])
        ->callAction(TestAction::make('editCapacity')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8]), ['min' => 3, 'max' => 12])
        ->assertHasNoFormErrors()
        ->assertNotified('Done');

    expect($aws->calls('RegisterScalableTarget'))->toBe([[
        'ServiceNamespace' => 'ecs',
        'ResourceId' => 'service/rhoaws/rhoaws',
        'ScalableDimension' => 'ecs:service:DesiredCount',
        'MinCapacity' => 3,
        'MaxCapacity' => 12,
    ]])
        ->and($nodeAudit(AuditAction::AutoscalingSetCapacity))
        ->status->toBe('succeeded')
        ->details->toBe(['service' => 'rhoaws', 'min' => 3, 'max' => 12]);
});

it('validates min and max: 1 ≤ min ≤ max ≤ 20', function (array $data, array $errors) use ($nodesRoutes, $writesSent, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes(NodesFixtures::scalingRoutes()));

    Livewire::test(Nodes::class)
        ->callAction(TestAction::make('editCapacity')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8]), $data)
        ->assertHasFormErrors($errors);

    expect($writesSent($aws))->toBe(0);
})->with([
    'min 0' => [['min' => 0, 'max' => 4], ['min']],
    'max 21' => [['min' => 2, 'max' => 21], ['max']],
    'max below min' => [['min' => 5, 'max' => 4], ['max']],
    'not a number' => [['min' => 'two', 'max' => 4], ['min']],
]);

it('refuses out-of-range min and max server side too', function (int $min, int $max) use ($nodesRoutes, $nodeAudit, $writesSent, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes(NodesFixtures::scalingRoutes()));

    expect(app(NodeActions::class)->setCapacity('rho', $min, $max)->status)->toBe(AuditStatus::Refused)
        ->and($writesSent($aws))->toBe(0)
        ->and($nodeAudit(AuditAction::AutoscalingSetCapacity))->status->toBe('refused');
})->with([[0, 4], [2, 21], [5, 4]]);

it('changes a policy target with PutScalingPolicy, every other field as read', function () use ($nodesRoutes, $nodeAudit, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes([...NodesFixtures::scalingRoutes(), 'PutScalingPolicy' => ['PolicyARN' => 'arn:x']]));

    Livewire::test(Nodes::class)
        ->callAction(TestAction::make('editPolicyTarget')->arguments(['service' => 'rho', 'policy' => 'rhoaws-requests', 'target' => 300]), ['target' => '450.5'])
        ->assertHasNoFormErrors()
        ->assertNotified('Done');

    expect($aws->calls('PutScalingPolicy'))->toBe([[
        'PolicyName' => 'rhoaws-requests',
        'ServiceNamespace' => 'ecs',
        'ResourceId' => 'service/rhoaws/rhoaws',
        'ScalableDimension' => 'ecs:service:DesiredCount',
        'PolicyType' => 'TargetTrackingScaling',
        'TargetTrackingScalingConfiguration' => [
            'TargetValue' => 450.5,
            'PredefinedMetricSpecification' => ['PredefinedMetricType' => 'ALBRequestCountPerTarget', 'ResourceLabel' => 'app/rhoaws/abc/targetgroup/rhoaws/def'],
            'ScaleOutCooldown' => 60,
            'ScaleInCooldown' => 300,
            'DisableScaleIn' => false,
        ],
    ]])
        ->and($nodeAudit(AuditAction::AutoscalingSetPolicyTarget))->status->toBe('succeeded')->target->toBe('rhoaws rhoaws-requests');
});

it('refuses an unknown policy and a non-positive target', function (string $policy, float $value) use ($nodesRoutes, $writesSent, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes(NodesFixtures::scalingRoutes()));

    expect(app(NodeActions::class)->setPolicyTarget('rho', $policy, $value)->status)->toBe(AuditStatus::Refused)
        ->and($writesSent($aws))->toBe(0);
})->with([
    'unknown policy' => ['rhoaws-memory', 70.0],
    'zero' => ['rhoaws-cpu', 0.0],
]);

it('sets the desired count within min and max', function () use ($nodesRoutes, $nodeAudit, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes([...NodesFixtures::scalingRoutes(), 'UpdateService' => ['service' => []]]));

    Livewire::test(Nodes::class)
        ->callAction(TestAction::make('setDesired')->arguments(['service' => 'rho', 'min' => 2, 'max' => 8, 'desired' => 1]), ['desired' => 5])
        ->assertHasNoFormErrors()
        ->assertNotified('Done');

    expect($aws->calls('UpdateService'))->toBe([['cluster' => 'rhoaws', 'service' => 'rhoaws', 'desiredCount' => 5]])
        ->and($nodeAudit(AuditAction::EcsSetDesiredCount))->status->toBe('succeeded');

    expect(app(NodeActions::class)->setDesiredCount('rho', 9)->status)->toBe(AuditStatus::Refused)
        ->and($aws->calls('UpdateService'))->toHaveCount(1);
});

it('refuses autoscaling changes without a fresh step-up, and on a service without a target', function () use ($nodesRoutes, $writesSent, $operate): void {
    $user = $this->actingAsVerifiedOperator($operate);
    $aws = $this->routeAws($nodesRoutes(NodesFixtures::scalingRoutes()));

    expect(app(NodeActions::class)->setCapacity('rho', 2, 4))->status->toBe(AuditStatus::Refused)
        ->and(app(NodeActions::class)->setDesiredCount('rho', 3))->status->toBe(AuditStatus::Refused);

    app(StepUp::class)->record($user);

    expect(app(NodeActions::class)->setCapacity('portal', 2, 4))->message->toBe('rhoaws-portal has no autoscaling target.')
        ->and(app(NodeActions::class)->setCapacity('platform-ops', 1, 1))->message->toBe(NodeActions::SelfRefusal)
        ->and($writesSent($aws))->toBe(0)
        ->and(AuditEntry::query()->where('status', 'refused')->whereIn('action', [AuditAction::AutoscalingSetCapacity->value, AuditAction::EcsSetDesiredCount->value])->count())->toBe(4);
});

it('shows "Not permitted" when the task role may not change autoscaling, or read it', function () use ($nodesRoutes, $nodeAudit, $operate): void {
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $this->routeAws($nodesRoutes([...NodesFixtures::scalingRoutes(), 'RegisterScalableTarget' => AwsFixtures::denied('RegisterScalableTarget')]));

    $result = app(NodeActions::class)->setCapacity('rho', 2, 6);

    expect($result->status)->toBe(AuditStatus::Failed)
        ->and($result->message)->toContain('Not permitted')->toContain('application-autoscaling:RegisterScalableTarget')
        ->and($nodeAudit(AuditAction::AutoscalingSetCapacity))->status->toBe('failed');

    $this->routeAws($nodesRoutes(['DescribeScalableTargets' => AwsFixtures::denied('DescribeScalableTargets')]));

    Livewire::test(Nodes::class)->assertOk()->assertSee(['Not permitted', 'application-autoscaling:DescribeScalableTargets', 'rhoaws:412']);
});

it('offers no actions while the page shows another app', function () use ($nodesRoutes, $writesSent, $operate): void {
    config()->set('ops.console.app', 'shop');
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes(['AssumeRole' => AwsFixtures::assumedRole(), 'UpdateService' => ['service' => []]]));

    Livewire::test(Nodes::class)
        ->assertSee("Actions are available only for this console's own app (platform).")
        ->assertDontSee(['Node actions', 'Restart service', 'Edit min/max', 'Set desired now', 'Unlock for 5 minutes'])
        ->assertActionHidden(TestAction::make('restartService')->arguments(['service' => 'web']))
        // A crafted Livewire call of the hidden action does nothing either.
        ->call('mountAction', 'restartService', ['service' => 'web'])
        ->call('callMountedAction')
        ->assertNotNotified('Done');

    // NodeActions never takes the page's app: "web" is not a hosting-app service.
    $result = app(NodeActions::class)->restartService('web');

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($result->message)->toBe('Unknown service web.')
        ->and($writesSent($aws))->toBe(0);
});

it('offers no actions with no hosting app configured', function () use ($nodesRoutes, $writesSent, $operate): void {
    $this->useTwoAwsApps();
    $this->steppedUp($this->actingAsVerifiedOperator($operate));
    $aws = $this->routeAws($nodesRoutes(['UpdateService' => ['service' => []]]));

    Livewire::test(Nodes::class)
        ->assertSee(NodeActions::NoHostingApp)
        ->assertDontSee(['Node actions', 'Restart service', 'Unlock for 5 minutes'])
        ->assertActionHidden(TestAction::make('restartService')->arguments(['service' => 'rho']));

    $result = app(NodeActions::class)->restartService('rho');

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($result->message)->toBe(NodeActions::NoHostingApp)
        ->and($writesSent($aws))->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::EcsRestartService->value)->value('status'))->toBe('refused');
});
