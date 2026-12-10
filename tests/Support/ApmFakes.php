<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use ArrayObject;
use Closure;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Apm\BreakdownRead;
use LaravelAwsOps\Apm\IssuesRead;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Apm\OverviewRead;
use LaravelAwsOps\Apm\RequestsRead;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * Faked APM reads and the faked issue status write for the Application
 * pages' tests (the module's overviewData, fakeOverview, fakeRequests and
 * fakeIssues). Each binds its fake in the container, where the pages
 * resolve the read classes.
 */
final class ApmFakes
{
    public const string Trace = '0b5d2b6e-7a43-4d1e-9a51-3c2f6f0e8d11';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed> OverviewRead data for a scope
     */
    public static function overviewData(ApmScope $scope, array $overrides = []): array
    {
        $requests = array_fill_keys($scope->buckets(), ['success_count' => 0, 'client_error_count' => 0, 'server_error_count' => 0, 'p95_ms' => null, 'avg_ms' => null]);
        $exceptions = array_fill_keys($scope->buckets(), ['call_count' => 0]);
        $jobs = array_fill_keys($scope->buckets(), ['processed_count' => 0, 'failed_count' => 0, 'released_count' => 0]);

        return array_replace([
            'totals' => ['requests' => 1_234, 'client_errors' => 10, 'server_errors' => 37, 'avg_ms' => 25.0, 'p95_ms' => 182.4, 'exceptions' => 5, 'jobs_processed' => 90, 'jobs_failed' => 2, 'jobs_released' => 0],
            'requests' => $requests,
            'exceptions' => $exceptions,
            'jobs' => $jobs,
            'slowest_routes' => [['route' => 'POST /api/orders', 'calls' => 12, 'p95_ms' => 912.5]],
            'slowest_queries' => [['sql' => 'select * from "wallets" where "owner_id" = ?', 'calls' => 3_000, 'total_ms' => 4_210.0, 'p95_ms' => 3.2]],
            'nodes' => [['server' => 'ip-10-0-1-5', 'requests' => 120, 'server_errors' => 2, 'avg_ms' => 20.0, 'p95_ms' => 88.0, 'exceptions' => 4]],
        ], $overrides);
    }

    /**
     * OverviewRead faked to return $data for whichever scope the page asks;
     * records the scopes.
     *
     * @param  (Closure(ApmScope): array<string, mixed>)|null  $data
     * @return ArrayObject<int, ApmScope>
     */
    public static function overview(?Closure $data = null, ?ReadOutcome $outcome = null): ArrayObject
    {
        /** @var ArrayObject<int, ApmScope> $scopes */
        $scopes = new ArrayObject;

        app()->instance(OverviewRead::class, new class($scopes, $data, $outcome) extends OverviewRead
        {
            /**
             * @param  ArrayObject<int, ApmScope>  $scopes
             * @param  (Closure(ApmScope): array<string, mixed>)|null  $data
             */
            public function __construct(private readonly ArrayObject $scopes, private readonly ?Closure $data, private readonly ?ReadOutcome $outcome) {}

            public function read(ApmScope $scope): ReadOutcome
            {
                $this->scopes[] = $scope;

                return $this->outcome ?? ReadOutcome::ok(($this->data ?? ApmFakes::overviewData(...))($scope));
            }
        });

        return $scopes;
    }

    /**
     * RequestsRead faked with fixed data; records the calls.
     *
     * @return ArrayObject<int, array{0: string, 1: string}>
     */
    public static function requests(): ArrayObject
    {
        /** @var ArrayObject<int, array{0: string, 1: string}> $calls */
        $calls = new ArrayObject;

        app()->instance(RequestsRead::class, new class($calls) extends RequestsRead
        {
            /** @param ArrayObject<int, array{0: string, 1: string}> $calls */
            public function __construct(private readonly ArrayObject $calls) {}

            public function routes(ApmScope $scope): ReadOutcome
            {
                $this->calls[] = ['routes', $scope->environment];

                return ReadOutcome::ok([[
                    'hash' => md5('POST /api/orders'), 'route' => 'POST /api/orders', 'calls' => 4_321, 'success' => 4_300,
                    'client_errors' => 20, 'server_errors' => 1, 'avg_ms' => 41.5, 'p95_ms' => 120.25, 'total_ms' => 179_321.0,
                ]]);
            }

            public function route(ApmScope $scope, string $hash): ReadOutcome
            {
                $this->calls[] = ['route', $hash];
                $series = array_fill_keys($scope->buckets(), ['success_count' => 1, 'client_error_count' => 0, 'server_error_count' => 0, 'p95_ms' => 12.0]);

                return ReadOutcome::ok([
                    'route' => 'POST /api/orders',
                    'totals' => ['call_count' => 4_321, 'success_count' => 4_300, 'client_error_count' => 20, 'server_error_count' => 1, 'avg_ms' => 41.5, 'p50_ms' => 30.0, 'p95_ms' => 120.25, 'p99_ms' => 400.0, 'max_ms' => 900.0],
                    'series' => $series,
                    'recent' => [[
                        'at' => '2026-11-24 12:30:05', 'trace' => ApmFakes::Trace, 'method' => 'POST', 'url' => '/api/orders?token=*',
                        'status' => 500, 'duration_ms' => 300.0, 'server' => 'ip-10-0-1-5', 'queries' => 7, 'exceptions' => 1,
                    ]],
                ]);
            }

            public function timeline(string $environment, string $trace): ReadOutcome
            {
                $this->calls[] = ['timeline', $trace];

                return ReadOutcome::ok([
                    'request' => [
                        'at' => '2026-11-24 12:30:05', 'method' => 'POST', 'url' => '/api/orders?token=*', 'route' => 'POST /api/orders', 'status' => 500,
                        'duration_ms' => 300.0, 'server' => 'ip-10-0-1-5', 'memory_mb' => 25.0,
                        'phases' => ['Bootstrap' => 1.0, 'Middleware' => null, 'Action' => 299.0, 'Render' => null, 'After middleware' => null, 'Sending' => null, 'Terminating' => null],
                    ],
                    'events' => [
                        ['offset_ms' => 2.0, 'type' => 'query', 'label' => 'select * from "wallets" where "owner_id" = ?', 'detail' => 'src/Http/OrderController.php:42', 'duration_ms' => 1.5, 'level' => null],
                        ['offset_ms' => 60.0, 'type' => 'exception', 'label' => 'Shop\\Exceptions\\WalletException: Insufficient funds', 'detail' => 'src/Services/Wallet.php:88', 'duration_ms' => null, 'level' => null],
                    ],
                    'truncated' => false,
                ]);
            }
        });

        return $calls;
    }

    /**
     * IssuesRead and IssueStatus faked (changeBy, which change() and the
     * agent act both reach); returns the status changes made, each
     * [environment, id, status, user id, user name].
     *
     * @return ArrayObject<int, array{0: string, 1: int, 2: string, 3: string, 4: ?string}>
     */
    public static function issues(string $status = 'open'): ArrayObject
    {
        /** @var ArrayObject<int, array{0: string, 1: int, 2: string, 3: string, 4: ?string}> $changes */
        $changes = new ArrayObject;

        app()->instance(IssuesRead::class, new class($status) extends IssuesRead
        {
            public function __construct(private readonly string $status) {}

            public function issues(ApmScope $scope, ?string $status): ReadOutcome
            {
                return ReadOutcome::ok([[
                    'id' => 7, 'type' => 'exception', 'subtype' => null, 'status' => $this->status, 'class' => 'Shop\\Exceptions\\WalletException',
                    'message' => 'Insufficient funds', 'first_seen' => '2026-11-20 08:00:00', 'last_seen' => '2026-11-24 12:31:00', 'occurrences' => 40, 'in_range' => 5,
                ]]);
            }

            public function issue(ApmScope $scope, int $id): ReadOutcome
            {
                return ReadOutcome::ok($id !== 7 ? null : [
                    'issue' => ['id' => 7, 'type' => 'exception', 'subtype' => null, 'status' => $this->status, 'class' => 'Shop\\Exceptions\\WalletException',
                        'message' => 'Insufficient funds', 'first_seen' => '2026-11-20 08:00:00', 'last_seen' => '2026-11-24 12:31:00', 'occurrences' => 40, 'fingerprint' => 'aa'],
                    'series' => array_fill_keys($scope->buckets(), ['call_count' => 0]),
                    'occurrences' => [['at' => '2026-11-24 12:31:10', 'trace' => ApmFakes::Trace, 'file' => 'src/Services/Wallet.php:88', 'server' => 'ip-10-0-1-5', 'handled' => false]],
                    'stack_trace' => '#0 src/Services/Wallet.php(88): debit()',
                    'activity' => [['at' => '2026-11-24 12:40:00', 'who' => 'NightOwl agent', 'action' => 'status_changed', 'from' => 'resolved', 'to' => 'open']],
                ]);
            }
        });

        app()->instance(IssueStatus::class, new class($changes) extends IssueStatus
        {
            /** @param ArrayObject<int, array{0: string, 1: int, 2: string, 3: string, 4: ?string}> $changes */
            public function __construct(private readonly ArrayObject $changes) {}

            public function changeBy(string $environment, int $id, string $status, string $userId, ?string $userName, array $meta = []): ?string
            {
                $this->changes[] = [$environment, $id, $status, $userId, $userName];

                return $id === 7 ? 'open' : null;
            }
        });

        return $changes;
    }

    /** BreakdownRead faked: every counter 3, one group named $name. */
    public static function breakdown(string $name): void
    {
        app()->instance(BreakdownRead::class, new class($name) extends BreakdownRead
        {
            public function __construct(private readonly string $name) {}

            public function read(ApmScope $scope, Breakdown $breakdown): ReadOutcome
            {
                $columns = array_values(array_unique(['call_count', ...array_keys($breakdown->sums)]));
                $sums = array_fill_keys($columns, 3);

                return ReadOutcome::ok([
                    'series' => array_fill_keys($scope->buckets(), array_fill_keys(array_keys($breakdown->chart), 0)),
                    'totals' => $sums + ($breakdown->durations ? ['avg_ms' => 12.5, 'p95_ms' => 40.0] : []),
                    'rows' => [['name' => $this->name, 'detail' => null, 'sums' => $sums, 'calls' => 3, 'avg_ms' => 12.5, 'p95_ms' => 40.0, 'total_ms' => 37.5]],
                ]);
            }
        });
    }
}
