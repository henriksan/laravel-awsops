<?php

declare(strict_types=1);

namespace LaravelAwsOps\Commands;

use Illuminate\Console\Command;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Signing\KeyPair;

/**
 * Stops trusting a paired console key (with its successor and the key it
 * replaces), from the member side. Keys in ops.agent.consoles are removed
 * from the config instead. Audited on the member as agent.unpaired.
 */
final class UnpairCommand extends Command
{
    protected $signature = 'ops:unpair
        {key_id : The console\'s fingerprint, as ops:pair --list shows it}
        {--force : Unpair without asking}';

    protected $description = 'Stop trusting a paired console key';

    public function handle(PairedConsoles $paired, AuditLog $audit): int
    {
        if (! filter_var(config('ops.agent.enabled'), FILTER_VALIDATE_BOOL)) {
            $this->error(PairCommand::RoleOff);

            return self::FAILURE;
        }

        $argument = $this->argument('key_id');
        $id = strtolower(is_string($argument) ? $argument : '');

        if (preg_match('/^[0-9a-f]{64}\z/', $id) !== 1) {
            $this->error('That is not a key id (64 hexadecimal characters).');

            return self::FAILURE;
        }

        if (in_array($id, self::configuredIds(), true)) {
            $this->error('That key is set in ops.agent.consoles; remove it from the config instead.');

            return self::FAILURE;
        }

        if ($paired->find($id) === null) {
            $this->error('No paired console has that key id.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Stop trusting console key {$id}? That console can no longer call this app.", false)) {
            $this->line('Not unpaired.');

            return self::FAILURE;
        }

        $removed = $paired->remove($id);

        $audit->record(AuditAction::AgentUnpaired, $id, ['via' => 'cli', 'removed' => $removed], AuditStatus::Succeeded);

        $this->info('Unpaired: '.implode(', ', $removed));

        return self::SUCCESS;
    }

    /**
     * Every valid key id in ops.agent.consoles, whatever their number.
     *
     * @return list<string>
     */
    private static function configuredIds(): array
    {
        $entries = config('ops.agent.consoles');
        $ids = [];

        foreach (is_array($entries) ? $entries : [] as $entry) {
            $raw = is_array($entry) && is_string($entry['public_key'] ?? null)
                ? KeyPair::publicKeyFromBase64($entry['public_key'])
                : null;

            if ($raw !== null) {
                $ids[] = KeyPair::fingerprint($raw);
            }
        }

        return $ids;
    }
}
