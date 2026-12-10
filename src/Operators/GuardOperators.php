<?php

declare(strict_types=1);

namespace LaravelAwsOps\Operators;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use LaravelAwsOps\Contracts\Operators;
use Throwable;

/**
 * The default Operators: the host's auth guard decides who is signed in, the
 * host's Gate decides what they may do, and Laravel Fortify (optional)
 * verifies TOTP codes. Every check fails closed.
 */
final class GuardOperators implements Operators
{
    public const string TotpSecretColumn = 'two_factor_secret';

    public const string TotpConfirmedColumn = 'two_factor_confirmed_at';

    private const string FortifyTotp = 'Laravel\\Fortify\\Contracts\\TwoFactorAuthenticationProvider';

    private const string Fortify = 'Laravel\\Fortify\\Fortify';

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly Gate $gate,
        private readonly Config $config,
        private readonly Container $container,
    ) {}

    public function current(): ?Authenticatable
    {
        $user = $this->auth->guard($this->guardName())->user();

        return $user !== null && $this->isOperator($user) ? $user : null;
    }

    public function can(string $ability, ?Authenticatable $operator = null): bool
    {
        $operator ??= $this->current();

        if ($operator === null || ! $this->isOperator($operator)) {
            return false;
        }

        return $this->gate->forUser($operator)->allows($ability);
    }

    public function hasTotp(?Authenticatable $operator = null): bool
    {
        $operator ??= $this->current();

        return $operator !== null
            && $this->container->bound(self::FortifyTotp)
            && filled(data_get($operator, self::TotpSecretColumn))
            && filled(data_get($operator, self::TotpConfirmedColumn));
    }

    /**
     * Any failure in the TOTP provider counts as a refusal.
     */
    public function verifyTotp(#[\SensitiveParameter] string $code, ?Authenticatable $operator = null): bool
    {
        $operator ??= $this->current();

        if ($operator === null || ! $this->hasTotp($operator)) {
            return false;
        }

        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $ciphertext = data_get($operator, self::TotpSecretColumn);

        if (! is_string($ciphertext)) {
            return false;
        }

        try {
            $secret = $this->encrypter()->decrypt($ciphertext);
        } catch (DecryptException) {
            return false;
        }

        if (! is_string($secret)) {
            return false;
        }

        try {
            $provider = $this->container->make(self::FortifyTotp);

            // The host may bind anything here, so keep the runtime guard.
            // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType
            if (! is_object($provider) || ! method_exists($provider, 'verify')) {
                return false;
            }

            return $provider->verify($secret, $code) === true;
        } catch (Throwable) {
            // Fail closed. Never rethrow or report: the trace's arguments would carry the decrypted secret.
            return false;
        }
    }

    public function displayName(?Authenticatable $operator = null): ?string
    {
        $operator ??= $this->current();

        if ($operator === null) {
            return null;
        }

        foreach (['name', 'email'] as $attribute) {
            $value = data_get($operator, $attribute);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        $identifier = $operator->getAuthIdentifier();

        return is_scalar($identifier) ? (string) $identifier : null;
    }

    private function guardName(): ?string
    {
        $guard = $this->config->get('ops.operators.guard');

        if (is_string($guard) && $guard !== '') {
            return $guard;
        }

        $default = $this->config->get('auth.defaults.guard');

        return is_string($default) && $default !== '' ? $default : null;
    }

    /**
     * The operator model: ops.operators.model, else the guard provider's model.
     * Null when neither names an existing class.
     *
     * @return class-string|null
     */
    private function operatorModel(): ?string
    {
        $model = $this->config->get('ops.operators.model');

        if ($model === null || $model === '') {
            $guard = $this->guardName();
            $provider = $guard === null ? null : $this->config->get("auth.guards.{$guard}.provider");
            $model = is_string($provider) ? $this->config->get("auth.providers.{$provider}.model") : null;
        }

        return is_string($model) && class_exists($model) ? $model : null;
    }

    private function isOperator(Authenticatable $user): bool
    {
        $configured = $this->config->get('ops.operators.model');

        // An explicitly configured model that is not a class admits nobody.
        if ($configured !== null && $configured !== '' && (! is_string($configured) || ! class_exists($configured))) {
            return false;
        }

        $model = $this->operatorModel();

        return $model === null || $user instanceof $model;
    }

    private function encrypter(): Encrypter
    {
        // Fortify is optional and its API may change, so keep the runtime guards.
        // @phpstan-ignore function.alreadyNarrowedType
        if (class_exists(self::Fortify) && method_exists(self::Fortify, 'currentEncrypter')) {
            $encrypter = (self::Fortify)::currentEncrypter();

            // @phpstan-ignore instanceof.alwaysTrue
            if ($encrypter instanceof Encrypter) {
                return $encrypter;
            }
        }

        /** @var Encrypter */
        return $this->container->make('encrypter');
    }
}
