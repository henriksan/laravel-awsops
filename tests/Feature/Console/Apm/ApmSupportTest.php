<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Apm\Breakdown;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Apm\NightOwlDatabase;
use LaravelAwsOps\Apm\Sketch;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Fixtures\User;

// The pure parts of the APM support classes. The module's Postgres-backed
// read tests move to Sprint 8 with AppConnection.

beforeEach(function (): void {
    config(['ops.apm.connection' => null, 'ops.apm.write_connection' => null, 'ops.apm.environments' => []]);
});

it('reports APM not configured without touching any connection when ops.apm.connection is null', function (): void {
    DB::shouldReceive('connection')->never();
    $ran = false;

    $outcome = (new NightOwlDatabase)->read(function (ConnectionInterface $db) use (&$ran): array {
        $ran = true;

        return [];
    });

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('APM is not configured (ops.apm.connection).')
        ->and($ran)->toBeFalse()
        ->and(NightOwlDatabase::isConfigured())->toBeFalse();

    config(['ops.apm.connection' => '  ']);

    expect(NightOwlDatabase::isConfigured())->toBeFalse();
});

it('maps SQLSTATE codes to advice that names no host, login, secret or platform name', function (string $state, string $cause): void {
    $pdo = new PDOException("SQLSTATE[{$state}]: secret host db.internal and SQL");
    $pdo->errorInfo = [$state, 7, 'detail'];
    $message = NightOwlDatabase::cause(new QueryException('nightowl_ro', 'select * from nightowl_request_rollups', [], $pdo));

    expect($message)->toContain($cause);

    foreach (['db.internal', 'select', 'nightowl_ro', 'PASSWORD', 'rhoaws', 'platform', 'deploy', 'NIGHTOWL_'] as $forbidden) {
        expect($message)->not->toContain($forbidden);
    }
})->with([
    'no tables yet' => ['42P01', 'tables are not there yet'],
    'no SELECT grant' => ['42501', 'may not read'],
    'wrong password' => ['28P01', 'login was refused'],
    'no database' => ['3D000', 'no NightOwl database'],
    'unreachable' => ['08006', 'could not be reached'],
    'anything else' => ['53300', 'SQLSTATE 53300'],
]);

it('falls back to the exception class when there is no SQLSTATE', function (): void {
    expect(NightOwlDatabase::cause(new RuntimeException('could not find driver at db.internal')))
        ->toBe('the NightOwl database could not be read (RuntimeException).');
});

it('returns no percentile without a sketch, and ms() converts microseconds', function (): void {
    // The NightOwl histogram class is installed for development since the
    // telemetry work (require-dev), so the class-absent branch is not reachable here.
    expect(class_exists(Sketch::HistogramClass))->toBeTrue()
        ->and(Sketch::percentileMs(null, 0.5))->toBeNull()
        ->and(Sketch::ms(1_500))->toBe(1.5)
        ->and(Sketch::ms('182400'))->toBe(182.4)
        ->and(Sketch::ms(null))->toBeNull();
});

it('parses ranges and scopes from input, falling back to the defaults for unknown values', function (): void {
    config(['app.env' => 'staging']);

    $scope = ApmScope::fromInput(null, null);

    expect(ApmScope::environments())->toBe(['staging'])
        ->and($scope->environment)->toBe('staging')
        ->and($scope->range)->toBe(ApmRange::Day);

    config(['ops.apm.environments' => ['shop', '', 42, 'shop-staging', 'shop']]);

    expect(ApmScope::environments())->toBe(['shop', 'shop-staging'])
        ->and(ApmScope::fromInput('shop-staging', '7d')->environment)->toBe('shop-staging')
        ->and(ApmScope::fromInput('shop-staging', '7d')->range)->toBe(ApmRange::Week)
        ->and(ApmScope::fromInput('elsewhere', '1y')->environment)->toBe('shop')
        ->and(ApmScope::fromInput('elsewhere', '1y')->range)->toBe(ApmRange::Day)
        ->and(ApmRange::options())->toBe(['1h' => 'Last hour', '6h' => 'Last 6 hours', '24h' => 'Last 24 hours', '7d' => 'Last 7 days', '14d' => 'Last 14 days', '30d' => 'Last 30 days'])
        ->and(ApmRange::Week->tier()->table('request'))->toBe('nightowl_request_hourly_rollups')
        ->and(ApmRange::Hour->tier()->table('request'))->toBe('nightowl_request_rollups');

    // The range ends at the end of the current bucket and spans exactly its length.
    $hour = new ApmScope('shop', ApmRange::Hour, CarbonImmutable::parse('2026-11-24 12:30:30', 'UTC'));

    expect($hour->to->format('Y-m-d H:i:s'))->toBe('2026-11-24 12:31:00')
        ->and($hour->from->format('Y-m-d H:i:s'))->toBe('2026-11-24 11:31:00')
        ->and($hour->buckets())->toHaveCount(60)
        ->and($hour->bucketLabel('2026-11-24 11:31:00'))->toBe('11:31');
});

it('refuses a status change when no write connection is configured', function (): void {
    DB::shouldReceive('connection')->never();
    $operator = new User(['name' => 'Ada Operator', 'email' => 'ops@example.test']);
    $operator->id = 1;

    $status = new IssueStatus;

    expect($status->isConfigured())->toBeFalse()
        ->and(fn () => $status->change('shop', 7, 'resolved', $operator))
        ->toThrow(RuntimeException::class, 'Issue status changes are not configured (ops.apm.write_connection).');
});

it('fromInputAmong picks the asked environment from the given list and falls back to the first for an unknown one', function (): void {
    $asked = ApmScope::fromInputAmong(['shop', 'shop-staging'], 'shop-staging', '7d');
    $unknown = ApmScope::fromInputAmong(['shop', 'shop-staging'], 'nope', 'nope');

    expect($asked->environment)->toBe('shop-staging')->and($asked->range)->toBe(ApmRange::Week)
        ->and($unknown->environment)->toBe('shop')->and($unknown->range)->toBe(ApmRange::Day);
});

it('fromInputAmong with an empty list uses production', function (): void {
    expect(ApmScope::fromInputAmong([], 'shop', null)->environment)->toBe('production')
        ->and(ApmScope::fromInputAmong(['', ''], null, null)->environment)->toBe('production');
});

it('fromInput still uses ops.apm.environments', function (): void {
    config(['ops.apm.environments' => ['shop', 'shop-staging']]);

    expect(ApmScope::fromInput('shop-staging', '1h')->environment)->toBe('shop-staging')
        ->and(ApmScope::fromInput('other', null)->environment)->toBe('shop')
        ->and(ApmScope::fromInput(null, null)->range)->toBe(ApmRange::Day);
});

it('maps each breakdown type to its factory and nothing else', function (): void {
    $factories = [
        'job' => Breakdown::jobs(),
        'command' => Breakdown::commands(),
        'scheduled_task' => Breakdown::scheduledTasks(),
        'query' => Breakdown::queries(),
        'cache' => Breakdown::cache(),
        'outgoing_request' => Breakdown::outgoing(),
    ];

    expect(array_keys($factories))->toBe(Breakdown::Types);

    foreach ($factories as $type => $factory) {
        $breakdown = Breakdown::forType($type);

        expect($breakdown?->type)->toBe($type)->and($breakdown?->heading)->toBe($factory->heading);
    }

    expect(Breakdown::forType('users'))->toBeNull()
        ->and(Breakdown::forType(''))->toBeNull()
        ->and(Breakdown::forType('job; drop table'))->toBeNull();
});
