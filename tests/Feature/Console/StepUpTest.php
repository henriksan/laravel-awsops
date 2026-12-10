<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
});

it('refuses a write without any step-up', function (): void {
    $user = $this->actingAsVerifiedOperator();

    expect(fn () => app(StepUp::class)->ensure($user))->toThrow(StepUpRequired::class)
        ->and(new StepUpRequired)->toBeInstanceOf(AccessDeniedHttpException::class);
});

it('accepts a write within five minutes of a right code', function (): void {
    $user = $this->actingAsVerifiedOperator();
    $stepUp = app(StepUp::class);

    expect($stepUp->confirm($user, $this->currentTotpCode($user)))->toBeTrue();

    $this->travel(299)->seconds();
    $stepUp->ensure($user);

    expect($stepUp->method($user))->toBe('totp')
        ->and(AuditEntry::query()->where('action', AuditAction::StepUpConfirmed->value)->where('status', 'ok')->where('step_up_method', 'totp')->count())->toBe(1);
});

it('refuses a write once the step-up is older than five minutes', function (): void {
    $user = $this->actingAsVerifiedOperator();
    $stepUp = app(StepUp::class);
    $stepUp->confirm($user, $this->currentTotpCode($user));

    $this->travel(StepUp::MaxAgeSeconds + 1)->seconds();

    expect(fn () => $stepUp->ensure($user))->toThrow(StepUpRequired::class)
        ->and($stepUp->method($user))->toBeNull();
});

it('refuses a wrong code, a recovery code and a password, and audits them', function (string $code): void {
    $user = $this->actingAsVerifiedOperator();
    $stepUp = app(StepUp::class);

    expect($stepUp->confirm($user, $code))->toBeFalse()
        ->and(fn () => $stepUp->ensure($user))->toThrow(StepUpRequired::class)
        ->and(AuditEntry::query()->where('action', AuditAction::StepUpFailed->value)->where('status', 'refused')->where('user_id', (string) $user->id)->count())->toBe(1);
})->with([
    'wrong code' => '000000',
    'recovery code' => 'Xk3vQ9mT2a-p7Lr8Wn4Yz',
    'password' => 'password',
]);

it('refuses a step-up made by another user in the same session', function (): void {
    $user = $this->actingAsVerifiedOperator();
    app(StepUp::class)->confirm($user, $this->currentTotpCode($user));

    $other = $this->operator(email: 'other@example.test');

    expect(fn () => app(StepUp::class)->ensure($other))->toThrow(StepUpRequired::class)
        ->and(fn () => app(StepUp::class)->ensure(null))->toThrow(StepUpRequired::class)
        ->and(app(StepUp::class)->isFresh($user))->toBeTrue();
});

it('refuses a step-up for a user without TOTP', function (): void {
    $user = $this->operator(totp: false);

    $provider = new class implements TwoFactorAuthenticationProvider
    {
        public int $calls = 0;

        public function generateSecretKey()
        {
            return 'unused';
        }

        public function qrCodeUrl($companyName, $companyEmail, $secret)
        {
            return '';
        }

        public function verify($secret, $code)
        {
            $this->calls++;

            return true;
        }
    };
    app()->instance(TwoFactorAuthenticationProvider::class, $provider);

    expect(app(StepUp::class)->confirm($user, '123456'))->toBeFalse()
        ->and(app(StepUp::class)->isFresh($user))->toBeFalse()
        ->and($provider->calls)->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::StepUpFailed->value)->count())->toBe(1);
});

it('is gone after forget()', function (): void {
    $user = $this->actingAsVerifiedOperator();
    $stepUp = app(StepUp::class);
    $stepUp->confirm($user, $this->currentTotpCode($user));

    $stepUp->forget();

    expect($stepUp->isFresh($user))->toBeFalse()
        ->and(session()->has(StepUp::SessionKey))->toBeFalse();
});

it('answers 403 when a write is refused', function (): void {
    Route::middleware('web')->post('/step-up-probe', static function (): string {
        app(StepUp::class)->ensure(auth()->user());

        return 'written';
    });

    $user = $this->actingAsVerifiedOperator();

    $this->post('/step-up-probe')
        ->assertForbidden()
        ->assertSee('Confirm with a fresh two-factor code or passkey first: a write needs a step-up from the last 5 minutes.');

    $this->steppedUp($user);

    $this->post('/step-up-probe')->assertOk()->assertSee('written');

    expect((new StepUpRequired)->getStatusCode())->toBe(403);
});
