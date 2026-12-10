<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use LaravelAwsOps\Security\OperatorMfa;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Tests\Fixtures\User;
use RuntimeException;

/**
 * Boots the console with Filament's providers and makes operators. Test
 * files add it with uses(InteractsWithConsole::class); the test case is a
 * LaravelAwsOps\Tests\TestCase.
 */
trait InteractsWithConsole
{
    /** @var array<string, list<string>> auth identifier => abilities granted */
    private array $consoleGrants = [];

    /** @var array<string, string> auth identifier => plain TOTP secret */
    private array $consoleTotpSecrets = [];

    /** @var array<string, object> abstract => instance, bound before any provider registers */
    private array $preBootBindings = [];

    /**
     * Bind an instance before the next boot's providers register, so a
     * provider's bindIf/singletonIf keeps it and booted() callbacks see it.
     */
    protected function bindBeforeBoot(string $abstract, object $instance): void
    {
        $this->preBootBindings[$abstract] = $instance;
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        foreach ($this->preBootBindings as $abstract => $instance) {
            $app->instance($abstract, $instance);
        }
    }

    /**
     * Boot with the console role on (real dependency detection), create the
     * users table, run every package migration and use Fortify for TOTP.
     * One Gate::before grants each operator exactly its recorded abilities
     * and leaves anything else to the Gate.
     *
     * @param  array<string, mixed>  $config
     * @param  bool  $agent  also turn the agent role on
     */
    protected function bootConsole(array $config = [], bool $agent = false): void
    {
        $this->consoleGrants = [];
        $this->consoleTotpSecrets = [];

        $this->rebootWith(agent: $agent, console: true, config: $config);
        $this->createUsersTable();
        $this->migrateSettingsTable();
        Totp::useFortify();

        Gate::before(function (?Authenticatable $user, string $ability): ?bool {
            if ($user === null) {
                return null;
            }

            return in_array($ability, $this->consoleGrants[(string) $user->getAuthIdentifier()] ?? [], true)
                ? true
                : null;
        });
    }

    /**
     * @param  list<string>  $abilities
     */
    protected function operator(array $abilities = ['infra_ops.view'], bool $totp = true, string $email = 'ops@example.test'): User
    {
        if ($totp) {
            [$user, $secret] = Totp::confirmedUser($email);
            $this->consoleTotpSecrets[(string) $user->getAuthIdentifier()] = $secret;
        } else {
            $user = User::query()->create(['name' => 'Ada Operator', 'email' => $email]);
        }

        $this->consoleGrants[(string) $user->getAuthIdentifier()] = array_values($abilities);

        return $user;
    }

    /**
     * Sign in a new operator who has passed this session's MFA check.
     *
     * @param  list<string>  $abilities
     */
    protected function actingAsVerifiedOperator(array $abilities = ['infra_ops.view'], bool $totp = true, string $email = 'ops@example.test'): User
    {
        $user = $this->operator($abilities, $totp, $email);

        $this->actingAs($user)->withSession([
            OperatorMfa::SessionKey => ['user_id' => $user->getAuthIdentifier(), 'at' => now()->getTimestamp()],
        ]);

        return $user;
    }

    /** Give the operator a fresh step-up in this session. */
    protected function steppedUp(User $user, string $method = StepUp::MethodTotp): void
    {
        $this->withSession([
            StepUp::SessionKey => ['user_id' => $user->getAuthIdentifier(), 'at' => now()->getTimestamp(), 'method' => $method],
        ]);
    }

    protected function currentTotpCode(User $user): string
    {
        $secret = $this->consoleTotpSecrets[(string) $user->getAuthIdentifier()]
            ?? throw new RuntimeException('This operator was made without TOTP.');

        return Totp::currentCode($secret);
    }
}
