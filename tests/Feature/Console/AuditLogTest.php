<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;

uses(InteractsWithConsole::class);

it('records who, what and from where', function (): void {
    $this->bootConsole();
    $operator = $this->operator(totp: false);
    $this->actingAs($operator);
    $this->app->instance('request', Request::create('/ops/logs', 'GET', server: [
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_USER_AGENT' => 'probe/1',
    ]));

    $entry = app(AuditLog::class)->record(AuditAction::QueryLogs, 'web', ['template' => 'errors']);
    $row = $entry->fresh();

    expect($row)
        ->user_id->toBe((string) $operator->getAuthIdentifier())
        ->user_email->toBe('Ada Operator')
        ->action->toBe('logs.query')
        ->target->toBe('web')
        ->details->toBe(['template' => 'errors'])
        ->status->toBe('ok')
        ->ip->toBe('203.0.113.9')
        ->user_agent->toBe('probe/1')
        ->finished_at->toBeNull()
        ->and($row->created_at)->not->toBeNull()
        ->and(Schema::getColumnListing('ops_audit'))->not->toContain('updated_at');
});

it('never deletes a row', function (): void {
    $this->bootConsole();
    $entry = app(AuditLog::class)->record(AuditAction::ViewCache);

    expect(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(fn () => AuditEntry::query()->delete())->toThrow(LogicException::class)
        ->and(fn () => AuditEntry::query()->update(['action' => 'mfa.verified']))->toThrow(LogicException::class)
        ->and(fn () => AuditEntry::query()->forceDelete())->toThrow(LogicException::class)
        ->and(fn () => AuditEntry::query()->truncate())->toThrow(LogicException::class)
        ->and(AuditEntry::query()->count())->toBe(1)
        ->and(DB::table('ops_audit')->value('action'))->toBe('view.cache');
});

it('never changes what a row says, only the settle columns', function (): void {
    $this->bootConsole();
    $log = app(AuditLog::class);
    $entry = $log->record(AuditAction::EcsStopTask, 'web', ['task' => 'abc'], AuditStatus::Pending);

    expect(fn () => $entry->fresh()->update(['action' => 'mfa.verified']))->toThrow(LogicException::class)
        ->and(fn () => $entry->fresh()->update(['target' => 'worker']))->toThrow(LogicException::class)
        ->and(fn () => $entry->fresh()->update(['details' => ['task' => 'other']]))->toThrow(LogicException::class)
        ->and(fn () => AuditEntry::query()->whereKey($entry->id)->update(['user_email' => 'x@example.test']))->toThrow(LogicException::class);

    $log->settle($entry->fresh(), AuditStatus::Succeeded);

    expect($entry->fresh())
        ->action->toBe('ecs.stop_task')
        ->target->toBe('web')
        ->details->toBe(['task' => 'abc'])
        ->status->toBe('succeeded')
        ->finished_at->not->toBeNull();
});

it('writes to the configured table', function (): void {
    $this->bootConsole(['ops.tables.audit' => 'infra_ops_audit']);

    app(AuditLog::class)->record(AuditAction::ViewDatabase);

    expect(Schema::hasTable('infra_ops_audit'))->toBeTrue()
        ->and(Schema::hasTable('ops_audit'))->toBeFalse()
        ->and(DB::table('infra_ops_audit')->value('action'))->toBe('view.database');
});

it('stores a string identifier', function (): void {
    $this->bootConsole();
    $operator = new GenericUser(['id' => 'a1b2-uuid', 'name' => 'Uuid Operator']);

    $entry = app(AuditLog::class)->record(AuditAction::ViewQueues, operator: $operator);

    expect($entry->fresh())
        ->user_id->toBe('a1b2-uuid')
        ->user_email->toBe('Uuid Operator');
});

it('truncates long targets and user agents to 255 characters', function (): void {
    $this->bootConsole();
    $this->app->instance('request', Request::create('/', 'GET', server: [
        'HTTP_USER_AGENT' => str_repeat('u', 400),
    ]));

    $entry = app(AuditLog::class)->record(AuditAction::ViewLogs, str_repeat('t', 300));

    expect($entry->fresh())
        ->target->toBe(str_repeat('t', 255))
        ->user_agent->toBe(str_repeat('u', 255));
});
