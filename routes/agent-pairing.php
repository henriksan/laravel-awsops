<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Agent\Http\Controllers\PairingController;

/*
|--------------------------------------------------------------------------
| Agent pairing
|--------------------------------------------------------------------------
|
| The one agent route no trusted key can sign yet: a console pairs by
| signing with the key it presents in the body (the signature's keyid is
| that key's fingerprint) and by presenting this app's one-time code.
| Loaded only while `ops.agent.enabled` is on, inside the
| `ops-agent-pairing` middleware group (network allow-list, rate limit,
| answer swept and signed once the code is accepted, signature verified
| in pairing mode). Add nothing else here: every other agent route goes in
| routes/agent.php.
|
*/

Route::prefix('v1')->name('v1.')->group(static function (): void {
    Route::post('pair', [PairingController::class, 'pair'])->name('pair');
});
