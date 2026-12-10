<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Console\HorizonWiring;
use LaravelAwsOps\Http\Middleware\EnsureOperator;
use LaravelAwsOps\Http\Middleware\EnsureOperatorMfa;
use LaravelAwsOps\Http\Middleware\GuardHorizonWrites;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;

/*
| Horizon is not installed in dev: Requirements::detectHorizonUsing() says
| whether it is, and a stand-in route group at /ops/horizon on the
| "horizon" middleware group takes the place of Horizon's own routes.
*/

uses(InteractsWithConsole::class);

$retryUrl = '/ops/horizon/api/jobs/retry/0b4b2d2a-6a52-4f0e-9a51-1d5d1e1e1e1e';

$audits = static fn (string $status): int => AuditEntry::query()->where('action', AuditAction::HorizonAction->value)->where('status', $status)->count();

$standIn = static function (): void {
    Route::middleware(HorizonWiring::MiddlewareGroup)->prefix('ops/horizon')->group(static function (): void {
        Route::get('/', static fn (): string => 'Horizon dashboard');
        Route::post('api/jobs/retry/{id}', static fn (): array => ['retried' => true]);
        Route::post('api/broken', static fn () => response('broken', 500));
    });
};

it('does nothing when Horizon is absent', function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => false);
    $this->bootConsole(['ops.console.domain' => 'ops.example.test']);

    expect(config('horizon'))->toBeNull()
        ->and(app('router')->getMiddlewareGroups())->not->toHaveKey(HorizonWiring::MiddlewareGroup)
        ->and(class_exists(Requirements::HorizonClass))->toBeFalse();
});

it('moves Horizon under the console path and domain when installed', function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => true);
    $this->bootConsole(['ops.console.domain' => 'ops.example.test']);

    expect(config('horizon.path'))->toBe('ops/horizon')
        ->and(config('horizon.domain'))->toBe('ops.example.test')
        ->and(config('horizon.middleware'))->toBe(['web', EnsureOperator::class, EnsureOperatorMfa::class, GuardHorizonWrites::class]);

    $this->bootConsole(['ops.console.path' => 'admin/ops']);

    expect(config('horizon.path'))->toBe('admin/ops/horizon')
        ->and(config('horizon.domain'))->toBeNull();

    // A host's own Horizon config (published config/horizon.php) is replaced.
    config()->set(['horizon.path' => 'horizon', 'horizon.domain' => 'elsewhere.example.test', 'horizon.middleware' => ['web']]);
    HorizonWiring::configure(config());

    expect(config('horizon.path'))->toBe('admin/ops/horizon')
        ->and(config('horizon.domain'))->toBeNull()
        ->and(config('horizon.middleware'))->toBe(HorizonWiring::middleware());
});

it('leaves Sentinel out of the horizon middleware group', function (): void {
    Requirements::detectHorizonUsing(static fn (): bool => true);
    $this->bootConsole();

    expect(app('router')->getMiddlewareGroups()[HorizonWiring::MiddlewareGroup])
        ->toBe(HorizonWiring::middleware())
        ->toBe(config('horizon.middleware'));
});

it('authorizes Horizon by the view ability only', function (): void {
    $this->bootConsole();
    $viewer = $this->operator();
    $operator = $this->operator(['infra_ops.operate', 'infra_ops.artisan'], email: 'other@example.test');

    $as = static function (?object $user): Request {
        $request = Request::create('/ops/horizon');
        $request->setUserResolver(static fn () => $user);

        return $request;
    };

    expect(HorizonWiring::authorize($as($viewer)))->toBeTrue()
        ->and(HorizonWiring::authorize($as($operator)))->toBeFalse()
        ->and(HorizonWiring::authorize($as(null)))->toBeFalse();
});

describe('the Horizon routes', function () use ($retryUrl, $audits, $standIn): void {
    beforeEach(function () use ($standIn): void {
        Requirements::detectHorizonUsing(static fn (): bool => true);
        $this->bootConsole();
        $standIn();
    });

    it('sends a guest to the sign-in URL and asks an operator for MFA first', function (): void {
        $this->get('/ops/horizon')->assertStatus(401);

        Route::get('login', static fn (): string => 'sign in')->name('login');
        Route::getRoutes()->refreshNameLookups();

        $this->get('/ops/horizon')->assertRedirect(url('login'));

        $this->actingAs($this->operator());
        $this->get('/ops/horizon')->assertRedirect(route('ops.console.mfa'));
    });

    it('refuses a signed-in user without view', function (): void {
        $this->actingAsVerifiedOperator(['infra_ops.operate']);

        $this->get('/ops/horizon')->assertForbidden();
    });

    it('shows Horizon to an operator with view after the MFA check', function (): void {
        $this->actingAsVerifiedOperator();

        $this->get('/ops/horizon')->assertOk()->assertSee('Horizon dashboard');
        expect(AuditEntry::query()->where('action', AuditAction::HorizonAction->value)->count())->toBe(0);
    });

    it('refuses a Horizon write without operate, and audits it', function () use ($retryUrl, $audits): void {
        $user = $this->actingAsVerifiedOperator();
        $this->steppedUp($user);

        $this->postJson($retryUrl)->assertForbidden()
            ->assertJsonPath('message', 'Horizon actions need the operate permission.')
            ->assertJsonMissingPath('retried');

        expect($audits('refused'))->toBe(1)
            ->and(AuditEntry::query()->value('target'))->toBe('POST '.ltrim($retryUrl, '/'));
    });

    it('refuses a Horizon write without a fresh step-up, and audits it', function () use ($retryUrl, $audits): void {
        $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);

        $this->postJson($retryUrl)->assertForbidden()->assertJsonMissingPath('retried');

        $this->steppedUp($user);
        $this->travel(StepUp::MaxAgeSeconds + 1)->seconds();

        $this->postJson($retryUrl)->assertForbidden()
            ->assertJsonPath('message', 'Unlock Horizon actions on the Queues page first (step-up, five minutes).');

        expect($audits('refused'))->toBe(2)
            ->and($audits('ok'))->toBe(0);
    });

    it('lets an operator with a fresh step-up write, and audits the outcome', function () use ($retryUrl): void {
        $user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.operate']);
        $this->steppedUp($user);

        $this->postJson($retryUrl)->assertOk()->assertJsonPath('retried', true);

        $ok = AuditEntry::query()->where('action', AuditAction::HorizonAction->value)->where('status', 'ok')->sole();

        expect($ok->target)->toBe('POST '.ltrim($retryUrl, '/'))
            ->and($ok->details)->toBe(['response_status' => 200])
            ->and($ok->step_up_method)->toBe(StepUp::MethodTotp);

        $this->postJson('/ops/horizon/api/broken')->assertStatus(500);

        $failed = AuditEntry::query()->where('action', AuditAction::HorizonAction->value)->where('status', 'failed')->sole();

        expect($failed->details)->toBe(['response_status' => 500]);
    });
});
