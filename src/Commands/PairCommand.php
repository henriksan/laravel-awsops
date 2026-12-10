<?php

declare(strict_types=1);

namespace LaravelAwsOps\Commands;

use Illuminate\Console\Command;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\TrustedConsoles;
use LaravelAwsOps\Signing\AppKeys;
use RuntimeException;

/**
 * Issues a one-time pairing code (10 minutes, once) with this app's
 * fingerprint, or lists the console keys this app trusts. The code is
 * printed once and never logged or stored in plain text.
 */
final class PairCommand extends Command
{
    public const string RoleOff = 'The agent role is off (ops.agent.enabled): there is nothing to pair.';

    protected $signature = 'ops:pair
        {--list : Show the console keys this app trusts and issue no code}';

    protected $description = 'Issue a one-time code to pair a console with this app, or list the trusted console keys';

    public function handle(AppKeys $keys, PairingCodes $codes, PairedConsoles $paired): int
    {
        if (! filter_var(config('ops.agent.enabled'), FILTER_VALIDATE_BOOL)) {
            $this->error(self::RoleOff);

            return self::FAILURE;
        }

        try {
            $key = $keys->current();
        } catch (RuntimeException $e) {
            // The message names the setting key, never a value.
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($key === null) {
            $key = $keys->create();
            $this->info('Created this app\'s signing key pair.');
        }

        $trusted = TrustedConsoles::from(config(), $paired);

        if ($this->option('list')) {
            $this->list($paired, $trusted->misconfigured);

            return self::SUCCESS;
        }

        $issued = $codes->issue();

        $this->line('Pairing code: '.$issued->code);
        $this->line('Valid for 10 minutes, once (until '.$issued->expiresAt->utc()->format('H:i:s').' UTC).');
        $this->line('This app\'s fingerprint (key id): '.$key->keyId());
        $this->line('On the console, open Apps → Add app and enter this app\'s base URL and the code. Then compare fingerprints: the console must show this one, and php artisan ops:pair --list here must show the console\'s.');

        if (TrustedConsoles::cap(config()) === []) {
            $this->warn('ops.agent.scopes is empty: a paired console can call nothing here until you list scopes there.');
        }

        if ($trusted->misconfigured || $trusted->count() >= TrustedConsoles::MaxKeys) {
            $this->warn('This app already trusts two console keys; pairing is refused until you unpair one (php artisan ops:unpair <key id>).');
        }

        return self::SUCCESS;
    }

    private function list(PairedConsoles $paired, bool $misconfigured): void
    {
        $config = TrustedConsoles::fromConfig(config())->all();
        $configIds = array_map(static fn ($console): string => $console->keyId, $config);
        $lines = [];

        foreach ($configIds as $id) {
            $lines[] = $id.'  config (ops.agent.consoles)';
        }

        foreach ($paired->all() as $entry) {
            if (in_array($entry->keyId, $configIds, true)) {
                continue;
            }

            $lines[] = $entry->keyId.'  paired  '.($entry->label ?? '-')
                .'  since '.$entry->pairedAt->utc()->format('Y-m-d H:i').' UTC'
                .($entry->replaces === null ? '' : '  [replaces '.substr($entry->replaces, 0, 12).']');
        }

        if ($lines === []) {
            $this->line('No console key is trusted yet.');
        }

        foreach ($lines as $line) {
            $this->line($line);
        }

        if ($misconfigured) {
            $this->warn('More than two console keys are configured or paired; the agent refuses every request until at most two remain.');
        }
    }
}
