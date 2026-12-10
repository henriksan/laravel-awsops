<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Http\Controllers\MfaChallengeController;
use LaravelAwsOps\Http\Middleware\EnsureOperatorMfa;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\OperatorMfa;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();

    // EnsureOperatorMfa on a request as a Livewire update sends it (POST).
    $this->ensureMfaOnPost = static fn (): Closure => static fn () => app(EnsureOperatorMfa::class)
        ->handle(Request::create('/livewire/update', 'POST'), static fn () => response('ok'));
});

it('refuses an operator without two-factor authentication', function (): void {
    $this->actingAs($this->operator(totp: false));

    $this->get('/ops')->assertForbidden()->assertSee('The ops console needs two-factor authentication')->assertSee('Enrol a second factor');
    $this->get('/ops/audit')->assertForbidden();
    $this->get(route('ops.console.mfa'))->assertForbidden();
    $this->post(route('ops.console.mfa.verify'), ['code' => '123456'])->assertForbidden();

    expect(($this->ensureMfaOnPost)())->toThrow(HttpException::class);

    try {
        ($this->ensureMfaOnPost)()();
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
});

it('refuses a TOTP that was set up but never confirmed', function (): void {
    $user = $this->operator();
    $user->forceFill(['two_factor_confirmed_at' => null])->save();

    $this->actingAs($user)->get('/ops')->assertForbidden();
});

it('sends an operator with TOTP to the challenge first', function (): void {
    $this->actingAs($this->operator());

    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));
    expect(route('ops.console.mfa'))->toBe(url('/ops-mfa'));
    $this->get(route('ops.console.mfa'))->assertOk()->assertSee('six-digit code');
});

it('refuses a Livewire update (non-GET) without the MFA check', function (): void {
    $this->actingAs($this->operator());

    try {
        ($this->ensureMfaOnPost)()();
        $this->fail('Expected a 403.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
});

it('opens the panel after a right code, starts a step-up and audits it', function (): void {
    $user = $this->operator();
    $this->actingAs($user);

    $this->get('/ops/audit')->assertRedirect(route('ops.console.mfa'));
    $sessionId = session()->getId();

    $this->post(route('ops.console.mfa.verify'), ['code' => $this->currentTotpCode($user)])
        ->assertSessionHasNoErrors()
        ->assertRedirect(url('/ops/audit'));

    expect(session()->getId())->not->toBe($sessionId)
        ->and(session(OperatorMfa::SessionKey)['user_id'])->toBe($user->getAuthIdentifier())
        ->and(app(OperatorMfa::class)->isVerified($user))->toBeTrue()
        ->and(app(StepUp::class)->isFresh($user))->toBeTrue()
        ->and(app(StepUp::class)->method($user))->toBe('totp')
        ->and(AuditEntry::query()->where('action', AuditAction::MfaVerified->value)->where('status', 'ok')->where('user_id', (string) $user->id)->where('step_up_method', 'totp')->count())->toBe(1);

    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));
});

it('refuses a wrong code and audits the refusal', function (): void {
    $user = $this->operator();
    $this->actingAs($user);

    $this->post(route('ops.console.mfa.verify'), ['code' => '000000'])->assertSessionHasErrors('code');

    expect(app(OperatorMfa::class)->isVerified($user))->toBeFalse()
        ->and(AuditEntry::query()->where('action', AuditAction::MfaFailed->value)->where('status', 'refused')->count())->toBe(1);

    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));
});

it('refuses a code that was already used', function (): void {
    $user = $this->operator();
    $code = $this->currentTotpCode($user);

    $this->actingAs($user)->post(route('ops.console.mfa.verify'), ['code' => $code])->assertSessionHasNoErrors();

    session()->forget(OperatorMfa::SessionKey);

    $this->post(route('ops.console.mfa.verify'), ['code' => $code])->assertSessionHasErrors('code');

    expect(app(OperatorMfa::class)->isVerified($user))->toBeFalse();
});

it('locks the challenge after too many wrong codes', function (): void {
    $user = $this->operator();
    $this->actingAs($user);

    foreach (range(1, MfaChallengeController::MaxAttempts) as $ignored) {
        $this->post(route('ops.console.mfa.verify'), ['code' => '000000']);
    }

    $this->post(route('ops.console.mfa.verify'), ['code' => $this->currentTotpCode($user)])
        ->assertSessionHasErrors('code');

    expect(session('errors')->first('code'))->toContain('Too many attempts')
        ->and(app(OperatorMfa::class)->isVerified($user))->toBeFalse()
        ->and(MfaChallengeController::throttleKey($user))->toBe('ops-mfa:'.$user->id);
});

it('asks again once the check is older than ops.console.mfa.session_minutes', function (): void {
    config()->set('ops.console.mfa.session_minutes', 10);
    $this->actingAsVerifiedOperator();

    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));

    $this->travel(11)->minutes();

    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));

    foreach (['ten', 0, -5, '30', 1.5, null] as $unusable) {
        config()->set('ops.console.mfa.session_minutes', $unusable);

        expect(OperatorMfa::lifetimeMinutes())->toBe(480, var_export($unusable, true));
    }

    config()->set('ops.console.mfa.session_minutes', 1);
    expect(OperatorMfa::lifetimeMinutes())->toBe(1);
});

it('keeps the check for 480 minutes by default', function (): void {
    expect(config('ops.console.mfa.session_minutes'))->toBe(480);

    $this->actingAsVerifiedOperator();

    $this->travel(479)->minutes();
    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));

    $this->travel(2)->minutes();
    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));
});

it('does not carry one user\'s MFA check over to another user', function (): void {
    $first = $this->operator(email: 'first@example.test');
    $second = $this->operator(email: 'second@example.test');

    $this->actingAs($second)->withSession([OperatorMfa::SessionKey => ['user_id' => $first->getAuthIdentifier(), 'at' => now()->getTimestamp()]]);

    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));

    // A string id never matches an int one.
    $this->withSession([OperatorMfa::SessionKey => ['user_id' => (string) $second->getAuthIdentifier(), 'at' => now()->getTimestamp()]]);

    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));
});

it('still refuses the challenge to a user without view', function (): void {
    $this->actingAs($this->operator(['infra_ops.operate']));

    $this->get(route('ops.console.mfa'))->assertForbidden();
    $this->post(route('ops.console.mfa.verify'), ['code' => '123456'])->assertForbidden();
});

it('sends a guest from the challenge to the sign-in URL, or 401', function (): void {
    $this->get(route('ops.console.mfa'))->assertStatus(401);
    $this->post(route('ops.console.mfa.verify'), ['code' => '123456'])->assertStatus(401);

    Route::get('login', static fn (): string => 'sign in')->name('login');
    Route::getRoutes()->refreshNameLookups();

    $this->get(route('ops.console.mfa'))->assertRedirect(url('login'));

    expect(app(Operators::class)->current())->toBeNull();
});
