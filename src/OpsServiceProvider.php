<?php

declare(strict_types=1);

namespace LaravelAwsOps;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LaravelAwsOps\Agent\ApmRedaction;
use LaravelAwsOps\Agent\AppActs;
use LaravelAwsOps\Agent\AppApm;
use LaravelAwsOps\Agent\AppReads;
use LaravelAwsOps\Agent\Http\Middleware\RestrictAgentNetwork;
use LaravelAwsOps\Agent\Http\Middleware\SignAgentResponse;
use LaravelAwsOps\Agent\Http\Middleware\VerifyAgentSignature;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\Readers\ScheduleRuns;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Artisan\LocalArtisanRuns;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsClientFactory;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Commands\AwsScaffoldCommand;
use LaravelAwsOps\Commands\KeysCommand;
use LaravelAwsOps\Commands\PairCommand;
use LaravelAwsOps\Commands\TelemetryMaintainCommand;
use LaravelAwsOps\Commands\TelemetryStatusCommand;
use LaravelAwsOps\Commands\UnpairCommand;
use LaravelAwsOps\Connections\AppConnections;
use LaravelAwsOps\Connections\AppWrites;
use LaravelAwsOps\Connections\CircuitBreaker;
use LaravelAwsOps\Connections\LocalConnection;
use LaravelAwsOps\Console\ConsoleReads;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Console\HorizonWiring;
use LaravelAwsOps\Console\SelectedApp;
use LaravelAwsOps\Contracts\Integrations;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Exceptions\MissingDependency;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Http\Middleware\ApplyOpsSettings;
use LaravelAwsOps\Http\Middleware\OpsHostOnly;
use LaravelAwsOps\Integrations\NullIntegrations;
use LaravelAwsOps\Operators\GuardOperators;
use LaravelAwsOps\Settings\DatabaseSettingsStore;
use LaravelAwsOps\Settings\OpsSettings;
use LaravelAwsOps\Settings\SettingsOverlay;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Telemetry\BatchClaims;
use LaravelAwsOps\Telemetry\NightOwlWriter;
use LaravelAwsOps\Telemetry\QueueIngest;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\TelemetrySchedule;
use LaravelAwsOps\Telemetry\TelemetryWiring;
use Symfony\Component\HttpFoundation\Response;

final class OpsServiceProvider extends ServiceProvider
{
    public const string AgentPrefix = 'ops-agent';

    public const string AgentMiddlewareGroup = 'ops-agent';

    public const string AgentPairingMiddlewareGroup = 'ops-agent-pairing';

    public const string ViewNamespace = 'ops';

    public const string AgentRateLimiter = 'ops-agent';

    private const int DefaultAgentRateLimit = 300;

    /**
     * The console packages found missing in register(), or null while the
     * console role is off. Probed once per boot.
     *
     * @var array<string, string>|null
     */
    private ?array $missingForConsole = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ops.php', 'ops');
        // The Settings page's stored values over the config, before anything
        // reads it at boot (telemetry's wiring included); again per request,
        // job and command (boot()).
        if ($this->settingsInUse()) {
            $this->app->booting(static fn (Application $app) => SettingsOverlay::apply($app));
        }

        if ($this->roleEnabled('ops.console.enabled')) {
            $this->missingForConsole = Requirements::missingForConsole();

            if ($this->missingForConsole === []) {
                $this->app->register(ConsolePanelProvider::class);
                // Before Horizon's own provider reads its config at boot.
                HorizonWiring::configure($this->app->make('config'));
            }
        }

        // Lazy defaults; a host binding always wins.
        $this->app->scopedIf(Operators::class, GuardOperators::class);
        $this->app->singletonIf(SettingsStore::class, DatabaseSettingsStore::class);
        $this->app->bindIf(OpsSettings::class);
        $this->app->singletonIf(Integrations::class, NullIntegrations::class);
        // The AWS layer: lazy, nothing is built or probed until a collector asks.
        $this->app->singletonIf(AwsApps::class, static fn (Application $app): AwsApps => AwsApps::fromConfig($app->make('config')));
        $this->app->singletonIf(AwsClientFactory::class, static fn (): AwsClientFactory => new AwsClientFactory);
        $this->app->bindIf(AwsResolver::class);
        // The console's view of the current app: which app the pages show,
        // and its collectors, built once per request.
        $this->app->scopedIf(SelectedApp::class);
        $this->app->bindIf(CurrentApp::class);
        $this->app->scopedIf(ConsoleReads::class);
        // This app's Ed25519 key pair, from the SettingsStore.
        $this->app->bindIf(AppKeys::class);
        // Not a singleton: each agent request sweeps with the current config.
        $this->app->bindIf(SecretScrubber::class, static fn (): SecretScrubber => SecretScrubber::fromEnvironment());
        // Paired console keys and the pending pairing code, from the
        // SettingsStore. Not singletons: each agent request reads the
        // current store.
        $this->app->bindIf(PairedConsoles::class);
        $this->app->bindIf(PairingCodes::class);
        // One circuit breaker per registry app, kept in the console cache.
        $this->app->bindIf(CircuitBreaker::class);
        // An app's reads and acts: this console's own in-process, a paired
        // app's over its agent API; AppWrites guards every act.
        $this->app->bindIf(AppReads::class);
        $this->app->bindIf(AppActs::class);
        $this->app->bindIf(ApmRedaction::class, static fn (): ApmRedaction => ApmRedaction::fromConfig());
        $this->app->bindIf(AppApm::class);
        $this->app->bindIf(LocalArtisanRuns::class);
        $this->app->bindIf(LocalConnection::class);
        $this->app->bindIf(AppConnections::class);
        $this->app->bindIf(AppWrites::class);
        // Telemetry: one writer per worker process, built lazily; nothing
        // here loads a NightOwl class until a batch is written.
        $this->app->singletonIf(TelemetryWriter::class, static fn (): NightOwlWriter => new NightOwlWriter);
        $this->app->bindIf(TelemetryCounters::class, static fn (Application $app): TelemetryCounters => TelemetryCounters::fromConfig($app));
        $this->app->bindIf(BatchClaims::class, static fn (Application $app): BatchClaims => BatchClaims::fromConfig($app));
        // The ingest Nightwatch records into: one per process, attached to
        // Nightwatch's Core on booting and again on booted, whatever the
        // roles (telemetry depends on ops.telemetry.enabled only).
        $this->app->singletonIf(QueueIngest::class, static fn (Application $app): QueueIngest => QueueIngest::fromContainer($app));
        $this->app->booting(fn () => TelemetryWiring::wire($this->app));
        $this->app->booted(fn () => TelemetryWiring::wire($this->app));
        // PasskeyVerifier is deliberately not bound: without a host binding,
        // passkey step-up is not offered.
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/ops.php' => config_path('ops.php'),
            ], 'ops-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'ops-migrations');

            // Offered whatever the roles: a fresh app has none on yet.
            $this->commands([AwsScaffoldCommand::class]);
        }

        if ($this->settingsInUse()) {
            $this->bootSettingsOverlay();
        }
        $this->bootTelemetry();

        $agent = $this->roleEnabled('ops.agent.enabled');
        $console = $this->roleEnabled('ops.console.enabled');

        if (! $agent && ! $console) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->commands([KeysCommand::class, PairCommand::class, UnpairCommand::class]);
        }

        if ($console) {
            $missing = $this->missingForConsole ?? Requirements::missingForConsole();

            if ($missing !== []) {
                throw MissingDependency::forConsole($missing);
            }
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($agent) {
            $this->bootAgent();
        }

        if ($console) {
            $this->bootConsoleRole();
        }
    }

    /**
     * Whatever the roles: the Settings page's values (SettingsOverlay) at
     * the start of every request, queued job and console command.
     */
    private function bootSettingsOverlay(): void
    {
        self::prependGlobalMiddleware($this->app->make(HttpKernelContract::class), ApplyOpsSettings::class);

        Event::listen(JobProcessing::class, fn () => SettingsOverlay::apply($this->app));
        Event::listen(CommandStarting::class, fn () => SettingsOverlay::apply($this->app));
    }

    /**
     * Telemetry depends on ops.telemetry.enabled only, never on the roles:
     * its commands are always offered, and its maintenance is scheduled
     * only when telemetry is on and its packages are installed (the probe
     * runs only then).
     */
    private function bootTelemetry(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([TelemetryStatusCommand::class, TelemetryMaintainCommand::class]);
        }

        $telemetry = TelemetryConfig::fromConfig(config());

        if ($telemetry->enabled && $telemetry->maintenanceEnabled && Requirements::missingForTelemetry() === []) {
            $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) => TelemetrySchedule::register($schedule, $telemetry));
        }
    }

    /** Not named bootConsole: Laravel 13.50 calls a provider's method of that name itself. */
    private function bootConsoleRole(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::ViewNamespace);

        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->loadRoutesFrom(__DIR__.'/../routes/ops-console.php');
        }

        $this->keepConsoleHostToConsole();

        $this->app->booted(static function (Application $app): void {
            // After every provider booted: Horizon defines its own group in boot().
            HorizonWiring::boot($app->make('router'));
            $app->make(Integrations::class)->registerConsoleLink(ConsolePanelProvider::consoleUrl());
        });
    }

    /**
     * With a domain, that host serves the console and nothing else
     * (OpsHostOnly, before routing: the host app boots all its routes).
     * Without one, no global middleware is added.
     */
    private function keepConsoleHostToConsole(): void
    {
        if (ConsolePanelProvider::domain() === null) {
            return;
        }

        self::pushGlobalMiddleware($this->app->make(HttpKernelContract::class), OpsHostOnly::class);
    }

    /**
     * Onto the framework's HTTP kernel, once. A host kernel that is not the
     * framework's has no global middleware list; nothing is pushed there.
     */
    private static function prependGlobalMiddleware(HttpKernelContract $kernel, string $middleware): void
    {
        if ($kernel instanceof HttpKernel && ! $kernel->hasMiddleware($middleware)) {
            $kernel->prependMiddleware($middleware);
        }
    }

    private static function pushGlobalMiddleware(HttpKernelContract $kernel, string $middleware): void
    {
        if ($kernel instanceof HttpKernel && ! $kernel->hasMiddleware($middleware)) {
            $kernel->pushMiddleware($middleware);
        }
    }

    /**
     * Whether anything here reads what the Settings page changes: a role, or
     * telemetry. With none, the overlay adds nothing to the app.
     */
    private function settingsInUse(): bool
    {
        return $this->roleEnabled('ops.agent.enabled')
            || $this->roleEnabled('ops.console.enabled')
            || filter_var(config('ops.telemetry.enabled', false), FILTER_VALIDATE_BOOL);
    }

    private function roleEnabled(string $key): bool
    {
        return filter_var(config($key, false), FILTER_VALIDATE_BOOL);
    }

    /**
     * The agent group, in order: network allow-list, per-IP rate limit,
     * own key + secret sweep + response signature, request signature.
     * Class-name strings only, so cached routes work.
     *
     * @return list<string>
     */
    public static function agentMiddleware(): array
    {
        return [
            RestrictAgentNetwork::class,
            ThrottleRequests::using(self::AgentRateLimiter),
            SignAgentResponse::class,
            VerifyAgentSignature::class,
        ];
    }

    /**
     * The pairing group: the agent group with the signature verified in
     * pairing mode (the key comes from the body and must prove itself)
     * instead of against a trusted key. Only POST v1/pair uses it.
     *
     * @return list<string>
     */
    public static function agentPairingMiddleware(): array
    {
        return [
            RestrictAgentNetwork::class,
            ThrottleRequests::using(self::AgentRateLimiter),
            SignAgentResponse::class,
            VerifyAgentSignature::class.':'.VerifyAgentSignature::PairingMode,
        ];
    }

    /** ops.agent.host, trimmed and lower-cased; null when empty or not a string. */
    public static function agentHost(): ?string
    {
        $host = config('ops.agent.host');

        if (! is_string($host)) {
            return null;
        }

        $host = strtolower(trim($host));

        return $host === '' ? null : $host;
    }

    /** ops.agent.rate_limit when it is a positive integer, else 300. */
    public static function agentRateLimit(): int
    {
        $limit = config('ops.agent.rate_limit');

        if (is_int($limit) && $limit > 0) {
            return $limit;
        }

        if (is_string($limit) && preg_match('/^[1-9][0-9]{0,8}\z/', $limit) === 1) {
            return (int) $limit;
        }

        return self::DefaultAgentRateLimit;
    }

    private function bootAgent(): void
    {
        $this->registerAgentRoutes();

        // The 429 is answered by the limit, not thrown: a thrown
        // ThrottleRequestsException is rendered by the app's handler, and
        // with APP_DEBUG on that body carries a stack trace with its paths.
        RateLimiter::for(
            self::AgentRateLimiter,
            static fn (Request $request): Limit => Limit::perMinute(self::agentRateLimit())
                ->by('ops-agent|'.$request->ip())
                ->response(static fn (Request $request, array $headers): Response => new Response(
                    Response::$statusTexts[Response::HTTP_TOO_MANY_REQUESTS],
                    Response::HTTP_TOO_MANY_REQUESTS,
                    ['Content-Type' => 'text/plain; charset=UTF-8', ...$headers],
                )),
        );

        // Laravel keeps no record of scheduled runs; these fail-open
        // listeners keep the last one per task for the schedule endpoint.
        Event::listen(ScheduledTaskFinished::class, [ScheduleRuns::class, 'finished']);
        Event::listen(ScheduledBackgroundTaskFinished::class, [ScheduleRuns::class, 'backgroundFinished']);
        Event::listen(ScheduledTaskFailed::class, [ScheduleRuns::class, 'failed']);
        Event::listen(ScheduledTaskSkipped::class, [ScheduleRuns::class, 'skipped']);
    }

    private function registerAgentRoutes(): void
    {
        /** @var Router $router */
        $router = $this->app->make('router');

        $router->middlewareGroup(self::AgentMiddlewareGroup, self::agentMiddleware());
        $router->middlewareGroup(self::AgentPairingMiddlewareGroup, self::agentPairingMiddleware());

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $host = self::agentHost();

        foreach ([
            self::AgentMiddlewareGroup => __DIR__.'/../routes/agent.php',
            self::AgentPairingMiddlewareGroup => __DIR__.'/../routes/agent-pairing.php',
        ] as $group => $routes) {
            $registrar = $router->prefix(self::AgentPrefix)
                ->middleware($group)
                ->name('ops.agent.');

            if ($host !== null) {
                $registrar = $registrar->domain($host);
            }

            $registrar->group($routes);
        }
    }
}
