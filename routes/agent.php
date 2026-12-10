<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Agent\Http\Controllers\ActController;
use LaravelAwsOps\Agent\Http\Controllers\ApmController;
use LaravelAwsOps\Agent\Http\Controllers\PairingController;
use LaravelAwsOps\Agent\Http\Controllers\ReadController;
use LaravelAwsOps\Agent\Http\Middleware\RequirePairedKey;
use LaravelAwsOps\Agent\Http\Middleware\RequireScope;
use LaravelAwsOps\Agent\Scope;

/*
|--------------------------------------------------------------------------
| Agent API
|--------------------------------------------------------------------------
|
| Loaded only while `ops.agent.enabled` is on, inside the `ops-agent`
| middleware group: signature verified against a trusted console key,
| answer swept for secrets and signed. Every route names a scope with
| RequireScope::for(), except the three key-management routes under
| pairing/, which use RequirePairedKey instead (a paired key may only
| manage itself: add its successor, drop the key it replaced, or remove
| itself). The pair route lives in routes/agent-pairing.php. Never add an
| unsigned route, and none is signature-only. APM reads (v1/apm/...) need
| the `apm` scope; they are read-only and refuse bad input with 422. An
| issue's status (POST v1/apm/issues/{id}/status) needs `act:apm`.
|
*/

Route::prefix('v1')->name('v1.')->group(static function (): void {
    Route::middleware(RequireScope::for(Scope::Read))->group(static function (): void {
        Route::get('health', [ReadController::class, 'health'])->name('health');
        Route::get('queues', [ReadController::class, 'queues'])->name('queues');
        Route::get('cache', [ReadController::class, 'cache'])->name('cache');
        Route::get('database', [ReadController::class, 'database'])->name('database');
        Route::get('schedule', [ReadController::class, 'schedule'])->name('schedule');
        Route::get('horizon', [ReadController::class, 'horizon'])->name('horizon');
        Route::get('app', [ReadController::class, 'app'])->name('app');
    });

    Route::middleware(RequireScope::for(Scope::Apm))->prefix('apm')->name('apm.')->group(static function (): void {
        Route::get('context', [ApmController::class, 'context'])->name('context');
        Route::get('overview', [ApmController::class, 'overview'])->name('overview');
        Route::get('requests', [ApmController::class, 'requests'])->name('requests');
        Route::get('routes/{hash}', [ApmController::class, 'route'])->where('hash', '[0-9a-f]{32}')->name('route');
        Route::get('issues', [ApmController::class, 'issues'])->name('issues');
        Route::get('issues/{id}', [ApmController::class, 'issue'])->where('id', '[0-9]{1,18}')->name('issue');
        Route::get('timeline/{trace}', [ApmController::class, 'timeline'])
            ->where('trace', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}')->name('timeline');
        Route::get('breakdown', [ApmController::class, 'breakdown'])->name('breakdown');
    });

    Route::middleware(RequireScope::for(Scope::ActApm))->group(static function (): void {
        Route::post('apm/issues/{id}/status', [ApmController::class, 'setIssueStatus'])
            ->where('id', '[0-9]{1,18}')->name('apm.issues.status');
    });

    Route::middleware(RequireScope::for(Scope::ActQueues))->group(static function (): void {
        Route::post('queues/failed/{id}/retry', [ActController::class, 'retryFailedJob'])
            ->where('id', '[A-Za-z0-9-]{1,64}')->name('queues.failed.retry');
        Route::post('queues/failed/{id}/forget', [ActController::class, 'forgetFailedJob'])
            ->where('id', '[A-Za-z0-9-]{1,64}')->name('queues.failed.forget');
    });

    Route::middleware(RequireScope::for(Scope::ActCache))->group(static function (): void {
        Route::post('cache/forget', [ActController::class, 'forgetCacheKey'])->name('cache.forget');
    });

    Route::middleware(RequireScope::for(Scope::ActArtisan))->group(static function (): void {
        Route::post('artisan', [ActController::class, 'runArtisan'])->name('artisan.run');
        Route::get('artisan/{run}', [ActController::class, 'showArtisanRun'])
            ->where('run', '[0-9]{1,18}')->name('artisan.show');
    });

    Route::middleware(RequirePairedKey::class)->prefix('pairing')->name('pairing.')->group(static function (): void {
        Route::post('rotate', [PairingController::class, 'rotate'])->name('rotate');
        Route::post('retire', [PairingController::class, 'retire'])->name('retire');
        Route::post('unpair', [PairingController::class, 'unpair'])->name('unpair');
    });
});
