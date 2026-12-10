<?php

declare(strict_types=1);

namespace LaravelAwsOps\Commands;

use Illuminate\Console\Command;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;

/**
 * Creates or shows this app's Ed25519 key pair. Prints the public key and
 * fingerprint only; the secret key is never printed.
 */
final class KeysCommand extends Command
{
    protected $signature = 'ops:keys
        {--rotate : Replace this app\'s key pair}
        {--force : Rotate without asking}';

    protected $description = 'Create or show this app\'s Ed25519 signing key (public key and fingerprint only)';

    public function handle(AppKeys $keys): int
    {
        if ($this->option('rotate') && $keys->exists()) {
            if (! $this->option('force') && ! $this->confirm('Replace this app\'s signing key? Consoles and agents that pinned the old fingerprint stop trusting this app.', false)) {
                $this->line('Not rotated.');
                $this->showIfReadable($keys);

                return self::FAILURE;
            }

            $key = $keys->rotate();
            $this->info('Rotated this app\'s signing key pair.');
        } else {
            $key = $keys->current();

            if ($key === null) {
                $key = $keys->create();
                $this->info('Created this app\'s signing key pair.');
            }
        }

        $this->show($key);

        return self::SUCCESS;
    }

    private function showIfReadable(AppKeys $keys): void
    {
        try {
            $key = $keys->current();
        } catch (RuntimeException) {
            return;
        }

        if ($key !== null) {
            $this->show($key);
        }
    }

    private function show(KeyPair $key): void
    {
        $this->line('Public key (Ed25519, base64): '.$key->publicKeyBase64());
        $this->line('Fingerprint (key id): '.$key->keyId());
    }
}
