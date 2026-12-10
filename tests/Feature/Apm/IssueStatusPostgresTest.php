<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use LaravelAwsOps\Apm\IssueStatus;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Tests\Support\InteractsWithNightOwlPostgres;

/*
 * IssueStatus against NightOwl's own tables on a real PostgreSQL: the
 * status row and the activity row NightOwl's API would write, by the
 * console's operator (change) or a named actor such as the agent's console
 * key (changeBy). Skipped with the reason unless OPS_TEST_PGSQL_DATABASE
 * is set.
 */

uses(InteractsWithNightOwlPostgres::class);

beforeEach(function (): void {
    $this->setUpNightOwlPostgres(['ops.apm.write_connection' => 'nightowl']);

    /** One open exception issue of $environment; its id. */
    $this->issue = function (string $environment = 'shop', string $hash = 'aa'): int {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return (int) $this->nightOwl()->table('nightowl_issues')->insertGetId([
            'type' => 'exception',
            'status' => 'open',
            'exception_class' => 'Shop\Exceptions\WalletException',
            'exception_message' => 'Insufficient funds',
            'group_hash' => $hash,
            'environment' => $environment,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    };
});

afterEach(function (): void {
    $this->tearDownNightOwlPostgres();
});

it('changes the status and records the activity with the actor and its meta', function (): void {
    $id = ($this->issue)();

    $previous = app(IssueStatus::class)->changeBy('shop', $id, 'resolved', 'agent:abc', 'Ada Operator', ['console_key' => 'abc123']);

    $activity = $this->nightOwl()->table('nightowl_issue_activity')->where('issue_id', $id)->get();

    expect($previous)->toBe('open')
        ->and($this->nightOwl()->table('nightowl_issues')->where('id', $id)->value('status'))->toBe('resolved')
        ->and($activity)->toHaveCount(1)
        ->and($activity[0]->user_id)->toBe('agent:abc')
        ->and($activity[0]->user_name)->toBe('Ada Operator')
        ->and($activity[0]->actor_type)->toBe('user')
        ->and($activity[0]->action)->toBe('status_changed')
        ->and($activity[0]->old_value)->toBe('open')
        ->and($activity[0]->new_value)->toBe('resolved')
        ->and(json_decode((string) $activity[0]->actor_meta, true))->toBe(['via' => 'laravel-awsops', 'console_key' => 'abc123']);
});

it('writes the operator\'s id and display name when the console changes it', function (): void {
    $id = ($this->issue)();
    $operator = new GenericUser(['id' => 42, 'name' => 'Ada Operator', 'email' => 'ada@example.test']);

    expect(app(IssueStatus::class)->change('shop', $id, 'ignored', $operator))->toBe('open');

    $activity = $this->nightOwl()->table('nightowl_issue_activity')->where('issue_id', $id)->sole();

    expect($activity->user_id)->toBe('42')
        ->and($activity->user_name)->toBe(app(Operators::class)->displayName($operator))
        ->and($activity->new_value)->toBe('ignored')
        ->and(json_decode((string) $activity->actor_meta, true))->toBe(['via' => 'laravel-awsops']);
});

it('returns null for an issue of another environment and writes nothing', function (): void {
    $id = ($this->issue)('shop-staging');

    expect(app(IssueStatus::class)->changeBy('shop', $id, 'resolved', 'agent:abc', 'Ada Operator'))->toBeNull()
        ->and($this->nightOwl()->table('nightowl_issues')->where('id', $id)->value('status'))->toBe('open')
        ->and($this->rows('nightowl_issue_activity'))->toBe(0);
});
