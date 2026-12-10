<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests;

use Aws\Credentials\Credentials;
use Aws\MockHandler;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsClientFactory;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Exceptions\MissingDependency;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Redis\ReadOnlyRedis;
use LaravelAwsOps\Settings\SettingsOverlay;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsRouter;
use LaravelAwsOps\Tests\Support\ConsoleProviders;
use LaravelAwsOps\Tests\Support\FakeRedisConnection;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;

/**
 * Every test starts with AWS faked: setUp() and rebootWith() bind an
 * AwsClientFactory on an empty MockHandler, so an AWS call no test queued
 * fails loudly instead of reaching AWS. A test that calls
 * refreshApplication() directly gets the provider's real, unfaked binding.
 */
abstract class TestCase extends Orchestra
{
    /** @var array{agent: bool, console: bool} */
    private array $roles = ['agent' => false, 'console' => false];

    /** @var array<string, mixed> config applied after the roles, before providers register */
    private array $bootConfig = [];

    /** @var list<class-string> providers registered after OpsServiceProvider */
    private array $extraProviders = [];

    private const array OpsEnvKeys = [
        'OPS_AGENT_ENABLED', 'OPS_CONSOLE_ENABLED', 'OPS_CONSOLE_DOMAIN', 'OPS_CONSOLE_PATH', 'OPS_AWS_REGION',
        'OPS_AGENT_HOST', 'OPS_AGENT_CACHE_STORE', 'OPS_DEPLOY_COMMIT',
        'OPS_TELEMETRY_ENABLED', 'OPS_TELEMETRY_MODE', 'OPS_TELEMETRY_CONNECTION', 'OPS_TELEMETRY_QUEUE',
        'OPS_TELEMETRY_CACHE_STORE', 'NIGHTWATCH_FORCE_REQUEST',
        // and the AWS SDK's environment credentials, for default-chain tests
        'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY',
        // and two app-style secrets, for the agent's secret-scrubbing tests
        'ACME_API_TOKEN', 'ACME_BANANA_CODE',
    ];

    /** @var array<string, array{0: string|false, 1: mixed, 2: mixed}> */
    private array $savedOpsEnv = [];

    protected function setUp(): void
    {
        // The Settings page's overlay keeps its values per process.
        SettingsOverlay::flush();

        parent::setUp();

        $this->fakeAws();
    }

    protected function tearDown(): void
    {
        $this->restoreOpsEnv();
        SettingsOverlay::flush();

        Requirements::detectFilamentUsing(null);
        Requirements::detectAwsSdkUsing(null);
        Requirements::detectHorizonUsing(null);
        Requirements::detectNightwatchUsing(null);
        Requirements::detectNightOwlUsing(null);

        parent::tearDown();
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        // A console host discovers Filament and its dependencies; an
        // agent-only host never registers them.
        return $this->roles['console']
            ? [...ConsoleProviders::discovered(), OpsServiceProvider::class, ...$this->extraProviders]
            : [OpsServiceProvider::class, ...$this->extraProviders];
    }

    /**
     * Testbench registers providers before defineEnvironment() runs, so the
     * roles and boot config are applied here too, right after the app's
     * configuration loads: OpsServiceProvider::register() reads the console
     * role, like a host whose config/ops.php is published. The whole ops
     * file goes in first because mergeConfigFrom() merges top-level keys only.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('ops', $this->freshOpsConfig());
        $app['config']->set('ops.agent.enabled', $this->roles['agent']);
        $app['config']->set('ops.console.enabled', $this->roles['console']);

        foreach ($this->bootConfig as $key => $value) {
            $app['config']->set($key, $value);
        }
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.cipher', 'AES-256-CBC');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('ops.agent.enabled', $this->roles['agent']);
        $app['config']->set('ops.console.enabled', $this->roles['console']);

        foreach ($this->bootConfig as $key => $value) {
            $app['config']->set($key, $value);
        }
        $app['config']->set('auth.providers.users.model', User::class);
        // No Redis connections: a read no test faked fails in the connector
        // before a socket opens.
        $app['config']->set('database.redis', ['client' => 'phpredis', 'options' => ['prefix' => '']]);
    }

    /**
     * Build a fresh application with the given roles. The new app has a new
     * in-memory database, so call this before creating any tables. $config
     * is set after the role switches and before any provider registers.
     *
     * @param  array<string, mixed>  $config
     * @param  list<class-string>  $providers  registered after OpsServiceProvider
     */
    protected function rebootWith(bool $agent = false, bool $console = false, array $config = [], array $providers = []): void
    {
        // A new app is a new process: the overlay starts empty.
        SettingsOverlay::flush();
        $this->roles = ['agent' => $agent, 'console' => $console];
        $this->bootConfig = $config;
        $this->extraProviders = $providers;

        $this->refreshApplication();
        $this->fakeAws();
    }

    /**
     * Bind an AwsClientFactory replying from this queue, in order, with
     * fixed credentials and no retries.
     */
    protected function fakeAws(mixed ...$queue): MockHandler
    {
        $handler = new MockHandler($queue);

        $this->app->instance(AwsClientFactory::class, new AwsClientFactory($handler, new Credentials('test', 'test'), retries: 0));

        return $handler;
    }

    /**
     * Bind an AwsClientFactory replying by command name, as often as asked.
     *
     * @param  array<string, mixed>  $routes
     */
    protected function routeAws(array $routes): AwsRouter
    {
        $router = new AwsRouter($routes);

        $this->app->instance(AwsClientFactory::class, new AwsClientFactory($router, new Credentials('test', 'test'), retries: 0));

        return $router;
    }

    /**
     * Replace ops.aws and forget the AwsApps singleton. The factory is kept,
     * so call this before fakeAws()/routeAws() when a test needs both.
     *
     * @param  array<string, mixed>  $aws
     */
    protected function useAwsConfig(array $aws): void
    {
        config()->set('ops.aws', $aws);
        $this->app->forgetInstance(AwsApps::class);
    }

    protected function useTwoAwsApps(): void
    {
        $this->useAwsConfig(AwsAppsFixture::twoApps());
    }

    /**
     * One app's clients, from the factory bound now. Call this after
     * fakeAws()/routeAws(): clients built before keep the earlier factory's
     * replies.
     */
    protected function awsClients(string $app = 'platform'): AwsAppClients
    {
        return $this->app->make(AwsResolver::class)->forApp($app);
    }

    /**
     * Bind one fake, shared by every Redis connection any configured app
     * names in its queues or redis_groups. Call this after useAwsConfig().
     *
     * @param  array<string, mixed>|null  $replies  null: every command fails
     */
    protected function fakeRedis(?array $replies = []): FakeRedisConnection
    {
        $fake = new FakeRedisConnection($replies);
        $connections = [];

        foreach ($this->app->make(AwsApps::class)->all() as $app) {
            foreach ([...array_values($app->queues), ...array_values($app->redisGroups)] as $entry) {
                $connections[$entry['redis_connection']] = true;
            }
        }

        foreach (array_keys($connections) as $connection) {
            $this->app->instance(ReadOnlyRedis::bindingFor((string) $connection), new ReadOnlyRedis($fake));
        }

        return $fake;
    }

    /**
     * Bind a fake for one Redis connection.
     *
     * @param  array<string, mixed>|null  $replies  null: every command fails
     */
    protected function fakeRedisConnection(string $connection, ?array $replies = []): FakeRedisConnection
    {
        $fake = new FakeRedisConnection($replies);

        $this->app->instance(ReadOnlyRedis::bindingFor($connection), new ReadOnlyRedis($fake));

        return $fake;
    }

    protected function pretendConsoleDependencies(bool $filament = true, bool $awsSdk = true): void
    {
        Requirements::detectFilamentUsing(static fn (): bool => $filament);
        Requirements::detectAwsSdkUsing(static fn (): bool => $awsSdk);
    }

    protected function migrationPath(): string
    {
        return dirname(__DIR__).'/database/migrations/2026_12_02_000000_create_ops_settings_table.php';
    }

    protected function migrateSettingsTable(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');

        expect(Artisan::call('migrate'))->toBe(0);
    }

    protected function createUsersTable(): void
    {
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('password')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    /**
     * Real path of a file or directory in this package. Throws when it does
     * not exist, so a path comparison never runs against an empty string.
     */
    protected function packagePath(string $relative): string
    {
        $path = realpath(dirname(__DIR__).'/'.$relative);

        if ($path === false) {
            throw new RuntimeException("Package path not found: {$relative}");
        }

        return $path;
    }

    /**
     * @return list<string>
     */
    protected function loadedMigrationPaths(): array
    {
        return array_values(array_map(
            static fn (string $path): string => realpath($path) ?: $path,
            app('migrator')->paths(),
        ));
    }

    /**
     * @return list<string>
     */
    protected function routeUris(): array
    {
        return array_values(array_map(
            static fn (RouteDefinition $route): string => $route->uri(),
            Route::getRoutes()->getRoutes(),
        ));
    }

    protected function bootFailure(Closure $boot): MissingDependency
    {
        try {
            $boot();
        } catch (MissingDependency $e) {
            return $e;
        }

        throw new RuntimeException('Expected MissingDependency, nothing was thrown.');
    }

    /**
     * Set an OPS_* variable in putenv, $_ENV and $_SERVER. The original
     * values are restored in tearDown().
     */
    protected function setOpsEnv(string $key, string $value): void
    {
        if (! in_array($key, self::OpsEnvKeys, true)) {
            throw new RuntimeException("Not an ops environment key: {$key}");
        }

        if (! array_key_exists($key, $this->savedOpsEnv)) {
            $this->savedOpsEnv[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    protected function restoreOpsEnv(): void
    {
        foreach ($this->savedOpsEnv as $key => [$putenv, $env, $server]) {
            $putenv === false ? putenv($key) : putenv("{$key}={$putenv}");

            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }

            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
        }

        $this->savedOpsEnv = [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function freshOpsConfig(): array
    {
        return require dirname(__DIR__).'/config/ops.php';
    }
}
