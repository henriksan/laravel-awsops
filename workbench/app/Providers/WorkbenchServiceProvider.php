<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Aws\Credentials\Credentials;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsClientFactory;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Security\OperatorMfa;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\AlarmFixtures;
use LaravelAwsOps\Tests\Support\AwsRouter;
use LaravelAwsOps\Tests\Support\FakeMember;
use LaravelAwsOps\Tests\Support\InfraModeFixtures;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use LaravelAwsOps\Tests\Support\NodeHealthFixtures;
use LaravelAwsOps\Tests\Support\NodesFixtures;
use LaravelAwsOps\Tests\Support\Totp;
use Workbench\App\Models\User;

/**
 * The demo console behind docs/images: the real console pages, answered by
 * the test fixtures. AWS replies come from an AwsRouter, GitHub and the two
 * paired members from Http fakes; a stray outbound request fails. It does
 * nothing outside the local environment, and its sign-in route answers
 * loopback clients only. Never part of the package: workbench/ is
 * autoload-dev and testbench.yaml registers this provider.
 */
final class WorkbenchServiceProvider extends ServiceProvider
{
    public const string OperatorEmail = 'ops@example.test';

    public const string LoginPath = 'workbench/login';

    /** @var array<string, string> registry key => member host */
    public const array Members = ['rho' => 'rho.example.test', 'shop' => 'shop.example.test'];

    private const array LoopbackAddresses = ['127.0.0.1', '::1'];

    /** A member's signing key, the same on every boot and in DemoSeeder. */
    public static function memberKey(string $key): KeyPair
    {
        return KeyPair::fromSeed(hash('sha256', "laravel-awsops workbench demo member {$key}", true));
    }

    public function boot(): void
    {
        if (! $this->app->environment('local')) {
            return;
        }

        config()->set('auth.providers.users.model', User::class);
        // AwsAppsFixture's platform and shop apps, platform with its ALB.
        $aws = NodeHealthFixtures::awsConfig();
        config()->set('ops.aws.region', $aws['region']);
        config()->set('ops.aws.apps', $aws['apps']);
        config(InfraModeFixtures::config());
        $this->app->forgetInstance(AwsApps::class);

        $this->app->instance(AwsClientFactory::class, new AwsClientFactory(new AwsRouter(self::awsRoutes()), new Credentials('demo', 'demo'), retries: 0));
        Totp::useFortify();
        $this->fakeHttp();

        Gate::before(static function (?Authenticatable $user, string $ability): ?bool {
            $abilities = array_filter(array_map(static fn (ConsolePermission $permission): ?string => $permission->ability(), ConsolePermission::cases()));

            return $user instanceof User && $user->email === self::OperatorEmail && in_array($ability, $abilities, true) ? true : null;
        });

        Route::middleware('web')->get(self::LoginPath, static function (Request $request): RedirectResponse {
            abort_unless(in_array($request->ip(), self::LoopbackAddresses, true), 403);

            $user = User::query()->where('email', self::OperatorEmail)->firstOrFail();
            Auth::login($user);
            $request->session()->regenerate();
            app(OperatorMfa::class)->markVerified($user);

            return redirect(self::target($request->query('to')));
        });
    }

    /**
     * $to when it is a relative path inside the console, else the console's
     * home: never another host, scheme or path.
     */
    public static function target(mixed $to): string
    {
        $home = '/'.trim((string) config('ops.console.path', 'ops'), '/');

        if (! is_string($to) || preg_match('#\A'.preg_quote($home, '#').'(?:/(?!\.\.?(?:/|\z))[A-Za-z0-9._~-]+)*/?\z#', $to) !== 1) {
            return $home;
        }

        return $to;
    }

    private function fakeHttp(): void
    {
        InfraModeFixtures::fake();

        foreach (self::Members as $key => $host) {
            FakeMember::fake($host, self::memberKey($key), static fn (ClientRequest $request): ?array => self::memberAnswer($key, $request));
        }

        Http::preventStrayRequests();
    }

    /**
     * What a member's agent reads answer: health, queues and the last deploy.
     *
     * @return array{0: array<string, mixed>, 1: int}|null
     */
    private static function memberAnswer(string $key, ClientRequest $request): ?array
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $busy = $key === 'shop';

        $data = match (true) {
            str_ends_with($path, '/v1/health') => ['database' => 'ok', 'cache' => 'ok'],
            str_ends_with($path, '/v1/queues') => [
                'queues' => [['name' => 'default', 'size' => $busy ? 42 : 3], ['name' => 'emails', 'size' => $busy ? 7 : 0]],
                'failed' => ['count' => $busy ? 2 : 0],
            ],
            str_ends_with($path, '/v1/app') => ['deploy_commit' => $busy ? '4f1c2a9b7d3e5f60718293a4b5c6d7e8f9012345' : '9e8d7c6b5a4f3e2d1c0b9a8f7e6d5c4b3a291807'],
            default => null,
        };

        return $data === null ? null : [['state' => 'ok', 'data' => $data], 200];
    }

    /**
     * The fixtures' AWS replies: the platform app's services, tasks and node
     * health from NodeHealthFixtures, the rest from IsolationFixtures, a few
     * alarms in every state and an hour of metric points per query.
     *
     * @return array<string, mixed>
     */
    private static function awsRoutes(): array
    {
        $generic = IsolationFixtures::routes();
        $platform = NodeHealthFixtures::routes();
        $byCluster = static fn (string $command): Closure => static function (array $args) use ($command, $generic, $platform): array {
            $reply = ($args['cluster'] ?? null) === 'rhoaws' ? $platform[$command] : $generic[$command];

            return $reply instanceof Closure ? $reply($args) : $reply;
        };

        return [
            ...$generic,
            ...NodesFixtures::scalingRoutes(),
            'DescribeServices' => $byCluster('DescribeServices'),
            'ListTasks' => $byCluster('ListTasks'),
            'DescribeTasks' => $byCluster('DescribeTasks'),
            'StartQuery' => $platform['StartQuery'],
            'GetQueryResults' => $platform['GetQueryResults'],
            'DescribeAlarms' => static fn (array $args): array => [
                'MetricAlarms' => [
                    AlarmFixtures::metricAlarm($args['AlarmNamePrefix'].'aurora-cpu', 'ALARM'),
                    AlarmFixtures::metricAlarm($args['AlarmNamePrefix'].'redis-memory', 'OK', 'Threshold Crossed: 1 datapoint [41.7] was not greater than the threshold (80.0).'),
                    AlarmFixtures::metricAlarm($args['AlarmNamePrefix'].'web-5xx', 'OK', 'Threshold Crossed: 1 datapoint [0.0] was not greater than the threshold (10.0).'),
                    AlarmFixtures::metricAlarm($args['AlarmNamePrefix'].'queue-depth', 'INSUFFICIENT_DATA', 'Insufficient Data: 1 datapoint was unknown.'),
                ],
                'CompositeAlarms' => [],
            ],
            'GetMetricData' => static fn (array $args): array => ['MetricDataResults' => array_map(static function (array $query): array {
                $now = CarbonImmutable::now('UTC')->startOfMinute();
                $metric = (string) ($query['MetricStat']['Metric']['MetricName'] ?? '');
                $stat = (string) ($query['MetricStat']['Stat'] ?? '');
                $wave = static fn (int $i): float => (sin($i / 6) + 1) / 2;
                $points = range(0, 59);

                $value = match (true) {
                    str_contains($metric, '5XX') => static fn (int $i): float => $i % 23 === 0 ? 1.0 : 0.0,
                    $metric === 'RequestCount' => static fn (int $i): float => round(900 + 600 * $wave($i)),
                    $metric === 'TargetResponseTime' && $stat === 'p95' => static fn (int $i): float => round(0.18 + 0.12 * $wave($i), 3),
                    $metric === 'TargetResponseTime' => static fn (int $i): float => round(0.06 + 0.04 * $wave($i), 3),
                    default => static fn (int $i): float => round(25 + (crc32((string) $query['Id']) % 30) + 15 * $wave($i), 2),
                };

                return [
                    'Id' => $query['Id'],
                    'StatusCode' => 'Complete',
                    'Timestamps' => array_map(static fn (int $i): string => $now->subMinutes($i)->toIso8601ZuluString(), $points),
                    'Values' => array_map($value, $points),
                ];
            }, $args['MetricDataQueries'])],
        ];
    }
}
