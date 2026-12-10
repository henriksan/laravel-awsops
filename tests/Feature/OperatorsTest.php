<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TotpProviderContract;
use Laravel\Fortify\Fortify;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Contracts\PasskeyVerifier;
use LaravelAwsOps\Operators\GuardOperators;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\Totp;

beforeEach(function (): void {
    $this->createUsersTable();
});

it('returns null for a guest and the signed-in user otherwise', function (): void {
    expect(app(Operators::class)->current())->toBeNull();

    $user = User::query()->create(['email' => 'ops@example.test']);
    $this->actingAs($user);

    expect(app(Operators::class)->current()?->getAuthIdentifier())->toBe($user->id);
});

it('honours the configured guard', function (): void {
    config([
        'auth.guards.ops' => ['driver' => 'session', 'provider' => 'users'],
        'ops.operators.guard' => 'ops',
    ]);
    $user = User::query()->create(['email' => 'ops@example.test']);

    $this->actingAs($user, 'web');
    expect(app(Operators::class)->current())->toBeNull();

    $this->actingAs($user, 'ops');
    expect(app(Operators::class)->current()?->getAuthIdentifier())->toBe($user->id);
});

it('refuses a non-operator model', function (): void {
    $this->actingAs(new GenericUser(['id' => 9]));

    expect(app(Operators::class)->current())->toBeNull();
});

it('refuses everyone when the configured model is not a class', function (): void {
    config(['ops.operators.model' => 'Missing\\OperatorModel']);
    $user = User::query()->create(['email' => 'ops@example.test']);
    Gate::define('ops.view', static fn (): bool => true);
    $this->actingAs($user);

    expect(app(Operators::class)->current())->toBeNull()
        ->and(app(Operators::class)->can('ops.view', $user))->toBeFalse();
});

it('checks abilities through the Gate', function (): void {
    Gate::define('ops.view', static fn (User $u): bool => $u->email === 'ops@example.test');
    $ops = User::query()->create(['email' => 'ops@example.test']);
    $other = User::query()->create(['email' => 'other@example.test']);

    expect(app(Operators::class)->can('ops.view'))->toBeFalse()
        ->and(app(Operators::class)->can('ops.view', $ops))->toBeTrue();

    $this->actingAs($ops);
    expect(app(Operators::class)->can('ops.view'))->toBeTrue()
        ->and(app(Operators::class)->can('ops.undefined'))->toBeFalse();

    $this->actingAs($other);
    expect(app(Operators::class)->can('ops.view'))->toBeFalse();
});

it('falls back from name to e-mail to id for the display name', function (): void {
    expect(app(Operators::class)->displayName())->toBeNull();

    $named = User::query()->create(['name' => 'Ada Operator', 'email' => 'ada@example.test']);
    $blank = User::query()->create(['name' => '  ', 'email' => 'blank@example.test']);
    $bare = User::query()->create();

    expect(app(Operators::class)->displayName($named))->toBe('Ada Operator')
        ->and(app(Operators::class)->displayName($blank))->toBe('blank@example.test')
        ->and(app(Operators::class)->displayName($bare))->toBe((string) $bare->id);
});

it('needs a confirmed secret for TOTP', function (): void {
    Totp::useFortify();
    $none = User::query()->create(['email' => 'none@example.test']);
    $unconfirmed = User::query()->create([
        'email' => 'unconfirmed@example.test',
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('SECRETSECRETSECR'),
    ]);
    [$confirmed] = Totp::confirmedUser();

    expect(app(Operators::class)->hasTotp($none))->toBeFalse()
        ->and(app(Operators::class)->hasTotp($unconfirmed))->toBeFalse()
        ->and(app(Operators::class)->hasTotp($confirmed))->toBeTrue();
});

it('has no TOTP without a verifier, and fails closed', function (): void {
    [$user, $secret] = Totp::confirmedUser();

    expect(app(Operators::class)->hasTotp($user))->toBeFalse()
        ->and(app(Operators::class)->verifyTotp(Totp::currentCode($secret), $user))->toBeFalse();
});

it('accepts the current code', function (): void {
    Totp::useFortify();
    [$user, $secret] = Totp::confirmedUser();
    [$second, $secondSecret] = Totp::confirmedUser('second@example.test');
    $spaced = substr_replace(Totp::currentCode($secondSecret), ' ', 3, 0);

    expect(app(Operators::class)->verifyTotp(Totp::currentCode($secret), $user))->toBeTrue()
        ->and($spaced)->toMatch('/^\d{3} \d{3}$/')
        ->and(app(Operators::class)->verifyTotp($spaced, $second))->toBeTrue();
});

it('refuses a replayed code', function (): void {
    Totp::useFortify();
    [$user, $secret] = Totp::confirmedUser();
    $code = Totp::currentCode($secret);

    expect(app(Operators::class)->verifyTotp($code, $user))->toBeTrue()
        ->and(app(Operators::class)->verifyTotp($code, $user))->toBeFalse();
});

it('refuses malformed codes without calling the provider', function (): void {
    $spy = new class implements TotpProviderContract
    {
        public int $calls = 0;

        public function generateSecretKey()
        {
            return '';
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
    app()->instance(TotpProviderContract::class, $spy);
    [$user] = Totp::confirmedUser();

    foreach (['abc123', '12345', '1234567', ''] as $code) {
        expect(app(Operators::class)->verifyTotp($code, $user))->toBeFalse();
    }

    expect($spy->calls)->toBe(0);
});

it('survives an undecryptable secret', function (): void {
    Totp::useFortify();
    $user = User::query()->create([
        'email' => 'ops@example.test',
        'two_factor_secret' => 'not-ciphertext',
        'two_factor_confirmed_at' => now(),
    ]);

    expect(app(Operators::class)->verifyTotp('123456', $user))->toBeFalse();
});

it('works for TOTP step-up with no PasskeyVerifier bound', function (): void {
    Totp::useFortify();
    [$user, $secret] = Totp::confirmedUser();
    $this->actingAs($user);

    expect(app()->bound(PasskeyVerifier::class))->toBeFalse()
        ->and(app(Operators::class)->verifyTotp(Totp::currentCode($secret)))->toBeTrue();
});

it('marks the TOTP code as sensitive', function (): void {
    $parameter = (new ReflectionMethod(GuardOperators::class, 'verifyTotp'))->getParameters()[0];

    expect($parameter->getName())->toBe('code')
        ->and($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('fails closed when the TOTP provider throws', function (): void {
    $provider = new class implements TotpProviderContract
    {
        public int $calls = 0;

        public function generateSecretKey()
        {
            return '';
        }

        public function qrCodeUrl($companyName, $companyEmail, $secret)
        {
            return '';
        }

        public function verify($secret, $code)
        {
            $this->calls++;

            throw new RuntimeException('provider failure');
        }
    };
    app()->instance(TotpProviderContract::class, $provider);
    [$user] = Totp::confirmedUser();

    expect(app(Operators::class)->verifyTotp('123456', $user))->toBeFalse()
        ->and($provider->calls)->toBe(1);
});

it('fails closed on a stored secret that is not base32', function (): void {
    Totp::useFortify();

    foreach (['not base32!!' => 'invalid@example.test', 'ABC' => 'short@example.test'] as $plainSecret => $email) {
        [$user] = Totp::confirmedUser($email, $plainSecret);

        expect(app(Operators::class)->hasTotp($user))->toBeTrue()
            ->and(app(Operators::class)->verifyTotp('123456', $user))->toBeFalse();
    }
});
