<?php

declare(strict_types=1);

use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Contracts\PasskeyVerifier;
use LaravelAwsOps\Http\Controllers\MfaChallengeController;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\OperatorMfa;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Tests\Support\FakePasskeyVerifier;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();

    // A browser credential as the passkey script posts it.
    $this->assertion = [
        'id' => 'credential-id',
        'rawId' => 'credential-id',
        'type' => 'public-key',
        'response' => [
            'authenticatorData' => 'data',
            'clientDataJSON' => 'client',
            'signature' => 'signature',
            'userHandle' => null,
        ],
    ];

    $this->usePasskeys = function (bool $registered = true, bool $verifies = true): FakePasskeyVerifier {
        $verifier = new FakePasskeyVerifier($registered, $verifies);
        app()->instance(PasskeyVerifier::class, $verifier);

        return $verifier;
    };

    $this->passkeyFailures = static fn (): int => AuditEntry::query()
        ->where('action', AuditAction::MfaFailed->value)
        ->where('status', 'refused')
        ->where('step_up_method', 'passkey')
        ->count();
});

it('offers the passkey next to the code, and the passkey alone to a passkey-only user', function (): void {
    ($this->usePasskeys)();

    $this->actingAs($this->operator())->get(route('ops.console.mfa'))
        ->assertOk()
        ->assertSee('six-digit code')
        ->assertSee('name="code"', false)
        ->assertSee('Use a passkey');

    $this->actingAs($this->operator(totp: false, email: 'passkey@example.test'));

    $this->get('/ops')->assertRedirect(route('ops.console.mfa'));
    $this->get(route('ops.console.mfa'))
        ->assertOk()
        ->assertDontSee('six-digit code')
        ->assertDontSee('name="code"', false)
        ->assertSee('Use a passkey');
});

it('offers no passkey without a verifier', function (): void {
    $this->actingAs($this->operator())->get(route('ops.console.mfa'))
        ->assertOk()
        ->assertSee('six-digit code')
        ->assertDontSee('Use a passkey');
});

it('issues options only for the signed-in operator with purpose ops-mfa', function (): void {
    $verifier = ($this->usePasskeys)();
    $this->actingAs($this->operator());

    $this->postJson(route('ops.console.mfa.passkey.options'))
        ->assertOk()
        ->assertExactJson(['challenge' => 'test']);

    expect($verifier->purposes())->toBe(['ops-mfa'])
        ->and(MfaChallengeController::PasskeyPurpose)->toBe('ops-mfa');
});

it('refuses options to a user without a passkey, and with no verifier bound', function (): void {
    $this->actingAs($this->operator());

    $this->postJson(route('ops.console.mfa.passkey.options'))->assertNotFound();
    $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)->assertNotFound();

    $verifier = ($this->usePasskeys)(registered: false);

    $this->postJson(route('ops.console.mfa.passkey.options'))->assertNotFound();
    $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)->assertNotFound();

    expect($verifier->calls)->toBe([]);
});

it('opens the panel for a passkey-only user, starts a step-up with method passkey, regenerates the session and audits it', function (): void {
    $verifier = ($this->usePasskeys)();
    $user = $this->operator(totp: false);
    $this->actingAs($user);

    $this->get('/ops/audit')->assertRedirect(route('ops.console.mfa'));
    $sessionId = session()->getId();

    $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)
        ->assertOk()
        ->assertExactJson(['result' => 'ok', 'callback' => url('/ops/audit')]);

    expect(session()->getId())->not->toBe($sessionId)
        ->and(app(OperatorMfa::class)->isVerified($user))->toBeTrue()
        ->and(app(StepUp::class)->isFresh($user))->toBeTrue()
        ->and(app(StepUp::class)->method($user))->toBe('passkey')
        ->and($verifier->calls)->toBe([['ops-mfa', $this->assertion]])
        ->and(AuditEntry::query()->where('action', AuditAction::MfaVerified->value)->where('step_up_method', 'passkey')->where('user_id', (string) $user->id)->count())->toBe(1);

    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));
});

it('accepts the passkey from a user who also has TOTP', function (): void {
    ($this->usePasskeys)();
    $user = $this->operator();
    $this->actingAs($user);

    $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)
        ->assertOk()
        ->assertJson(['result' => 'ok', 'callback' => url('/ops')]);

    expect(app(OperatorMfa::class)->isVerified($user))->toBeTrue();
});

it('refuses an assertion the verifier rejects', function (): void {
    ($this->usePasskeys)(verifies: false);
    $user = $this->operator(totp: false);
    $this->actingAs($user);

    $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'The passkey could not be verified.']);

    expect(app(OperatorMfa::class)->isVerified($user))->toBeFalse()
        ->and(app(StepUp::class)->isFresh($user))->toBeFalse()
        ->and(($this->passkeyFailures)())->toBe(1);
});

it('refuses an assertion that is not a credential', function (): void {
    $verifier = ($this->usePasskeys)();
    $this->actingAs($this->operator(totp: false));

    $this->postJson(route('ops.console.mfa.passkey'), ['id' => 'x'])->assertUnprocessable();

    expect($verifier->calls)->toBe([]);
});

it('locks the passkey after too many failures, sharing the budget with TOTP codes', function (): void {
    ($this->usePasskeys)(verifies: false);
    $user = $this->operator();
    $this->actingAs($user);

    foreach (range(1, 3) as $ignored) {
        $this->post(route('ops.console.mfa.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
    }

    foreach (range(1, 2) as $ignored) {
        $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)->assertUnauthorized();
    }

    // The budget is spent: a right code is refused now, and so is the passkey.
    ($this->usePasskeys)(verifies: true);

    $this->postJson(route('ops.console.mfa.passkey'), $this->assertion)
        ->assertStatus(429)
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Too many attempts'));

    $this->post(route('ops.console.mfa.verify'), ['code' => $this->currentTotpCode($user)])->assertSessionHasErrors('code');

    expect(app(OperatorMfa::class)->isVerified($user))->toBeFalse();
});

it('refuses a user with neither TOTP nor a passkey', function (): void {
    ($this->usePasskeys)(registered: false);
    $this->actingAs($this->operator(totp: false));

    $this->get('/ops')->assertForbidden()->assertSee('The ops console needs two-factor authentication');
    $this->get(route('ops.console.mfa'))->assertForbidden();
});

it('confirms a step-up with a fresh passkey and audits it', function (): void {
    $verifier = ($this->usePasskeys)();
    $user = $this->actingAsVerifiedOperator();

    expect(app(StepUp::class)->isFresh($user))->toBeFalse();

    $this->postJson(route('ops.console.step-up.passkey.options'))->assertOk()->assertExactJson(['challenge' => 'test']);
    $this->postJson('/ops-mfa/step-up/passkey', $this->assertion)->assertOk()->assertExactJson(['result' => 'ok']);

    expect(app(StepUp::class)->isFresh($user))->toBeTrue()
        ->and(app(StepUp::class)->method($user))->toBe('passkey')
        ->and($verifier->purposes())->toBe(['ops-step-up', 'ops-step-up'])
        ->and(AuditEntry::query()->where('action', AuditAction::StepUpConfirmed->value)->where('step_up_method', 'passkey')->count())->toBe(1);
});

it('refuses a step-up assertion the verifier rejects, and never accepts the MFA purpose for step-up', function (): void {
    $verifier = ($this->usePasskeys)(verifies: false);
    $user = $this->actingAsVerifiedOperator();

    $this->postJson(route('ops.console.step-up.passkey'), $this->assertion)
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'The passkey could not be verified.']);

    expect(app(StepUp::class)->isFresh($user))->toBeFalse()
        ->and(AuditEntry::query()->where('action', AuditAction::StepUpFailed->value)->where('status', 'refused')->where('step_up_method', 'passkey')->count())->toBe(1);

    // Options issued for the MFA challenge, then a step-up: the step-up still asks for its own purpose.
    $verifier = ($this->usePasskeys)(verifies: true);
    $this->postJson(route('ops.console.mfa.passkey.options'))->assertOk();
    $this->postJson(route('ops.console.step-up.passkey'), $this->assertion)->assertOk();

    expect($verifier->purposes())->toBe(['ops-mfa', 'ops-step-up'])
        ->and(StepUp::PasskeyPurpose)->toBe('ops-step-up')
        ->and(StepUp::PasskeyPurpose)->not->toBe(MfaChallengeController::PasskeyPurpose);
});

it('refuses a step-up by passkey without a verifier', function (): void {
    $user = $this->actingAsVerifiedOperator();

    $this->postJson(route('ops.console.step-up.passkey.options'))->assertNotFound();
    $this->postJson(route('ops.console.step-up.passkey'), $this->assertion)->assertNotFound();

    expect(app(StepUp::class)->confirmWithPasskey($user, $this->assertion))->toBeFalse()
        ->and(app(StepUp::class)->isFresh($user))->toBeFalse();
});

it('needs the MFA check before a step-up', function (): void {
    $verifier = ($this->usePasskeys)();
    $this->actingAs($this->operator());

    $this->postJson(route('ops.console.step-up.passkey.options'))->assertForbidden();
    $this->postJson(route('ops.console.step-up.passkey'), $this->assertion)->assertForbidden();

    expect($verifier->calls)->toBe([]);
});

it('renders the "Confirm with passkey" button for the step-up only when a passkey is offered', function (): void {
    $this->actingAsVerifiedOperator();

    $without = view('ops::partials.step-up', ['stepUpError' => null])->render();

    ($this->usePasskeys)();
    $with = view('ops::partials.step-up', ['stepUpError' => null])->render();

    expect($without)->toContain('wire:model="stepUpCode"')->not->toContain('Confirm with passkey')
        ->and($with)->toContain('wire:model="stepUpCode"')->toContain('Confirm with passkey')
        // @js escapes the slashes of the URL.
        ->toContain(str_replace('/', '\\/', route('ops.console.step-up.passkey.options')));
});
