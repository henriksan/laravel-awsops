<?php

declare(strict_types=1);

namespace Workbench\Database\Seeders;

use Illuminate\Database\Seeder;
use Laravel\Fortify\Fortify;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Signing\AppKeys;
use PragmaRX\Google2FA\Google2FA;
use Workbench\App\Models\User;
use Workbench\App\Providers\WorkbenchServiceProvider;

/**
 * The demo console's data: one operator with TOTP confirmed, this
 * console's signing key, two paired apps whose keys are the ones the
 * workbench's fake members sign with, and a placeholder GitHub token
 * (GitHub is faked, the token is never sent anywhere).
 */
final class DemoSeeder extends Seeder
{
    public const string Token = 'workbench-demo-token';

    public function run(): void
    {
        User::query()->updateOrCreate(['email' => WorkbenchServiceProvider::OperatorEmail], [
            'name' => 'Demo Operator',
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);

        $keys = app(AppKeys::class);

        if (! $keys->exists()) {
            $keys->create();
        }

        foreach (WorkbenchServiceProvider::Members as $key => $host) {
            $member = WorkbenchServiceProvider::memberKey($key);

            OpsApp::query()->updateOrCreate(['key' => $key], [
                'name' => ucfirst($key),
                'base_url' => "https://{$host}",
                'environment' => 'production',
                'agent_public_key' => $member->publicKeyBase64(),
                'agent_key_id' => $member->keyId(),
                'scopes' => ['read'],
                'status' => AppStatus::Trusted,
            ]);
        }

        app(SettingsStore::class)->set(InfraModeClient::TokenKey, self::Token);
    }
}
