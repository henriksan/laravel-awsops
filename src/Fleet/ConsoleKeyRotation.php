<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use Illuminate\Http\Client\ConnectionException;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;

/**
 * Rotates this console's key across every trusted app, as a state machine
 * that a failure leaves in a safe state and rotating again resumes:
 *
 * 1. a pending key is introduced to every trusted app (v1/pairing/rotate,
 *    signed with the current key), so each app trusts both keys;
 * 2. only when every app accepted, the console switches to the pending key
 *    (the old secret is discarded) and remembers the old fingerprint;
 * 3. each app drops the old key (v1/pairing/retire, signed with the new
 *    key); when all did, the marker is forgotten.
 *
 * Untrusted apps are skipped and named; they keep trusting a public key
 * whose secret no longer exists. Fleet permission, step-up and the
 * fleet.console_key_rotated audit come from FleetWrites.
 */
final class ConsoleKeyRotation
{
    private const string Target = 'console key';

    public function __construct(
        private readonly FleetWrites $writes,
        private readonly AppKeys $keys,
        private readonly FleetClient $fleet,
    ) {}

    public function rotate(): ActionResult
    {
        $trusted = $this->trustedApps();
        $skipped = OpsApp::query()->where('status', '!=', AppStatus::Trusted->value)->orderBy('key')->pluck('key')->all();

        return $this->writes->perform(AuditAction::FleetConsoleKeyRotated, self::Target, [
            'from_key_id' => $this->currentKeyId(),
            'phase' => $this->phase(),
            'apps' => array_map(static fn (OpsApp $app): string => $app->key, $trusted),
            'skipped' => $skipped,
        ],
            check: $this->keyProblem(...),
            write: function () use ($trusted, $skipped): ActionResult {
                $operator = $this->writes->operatorName();

                if ($this->keys->retiringKeyId() !== null) {
                    return $this->retire($trusted, $operator)
                        ?? ActionResult::succeeded("Finished the earlier rotation: every app now trusts only {$this->currentKeyId()}. Rotate again for a new key.");
                }

                $new = $this->keys->beginRotation();
                $refused = [];

                foreach ($trusted as $app) {
                    $why = $this->call($app, 'v1/pairing/rotate', ['public_key' => $new->publicKeyBase64()], $operator);

                    if ($why !== null) {
                        $refused[] = "{$app->key}: {$why}";
                    }
                }

                if ($refused !== []) {
                    return ActionResult::failed('Not rotated yet: '.self::names($refused).' did not accept the new key ('.implode('; ', $refused).'). The old key stays in use; fix or remove those apps, then rotate again to continue.');
                }

                $current = $this->keys->completeRotation();

                $failure = $this->retire($trusted, $operator);

                if ($failure !== null) {
                    return $failure;
                }

                $message = "Rotated the console key: new fingerprint {$current->keyId()}. ".count($trusted).' app(s) now trust only the new key.';

                if ($skipped !== []) {
                    $message .= ' Skipped (untrusted): '.implode(', ', $skipped).'.';
                }

                return ActionResult::succeeded($message);
            },
        );
    }

    /**
     * Ask every app to drop the key the current one replaced; null when all did.
     *
     * @param  list<OpsApp>  $apps
     */
    private function retire(array $apps, string $operator): ?ActionResult
    {
        $failed = [];

        foreach ($apps as $app) {
            $why = $this->call($app, 'v1/pairing/retire', [], $operator);

            if ($why !== null) {
                $failed[] = "{$app->key}: {$why}";
            }
        }

        if ($failed === []) {
            $this->keys->finishRetiring();

            return null;
        }

        return ActionResult::failed("The key {$this->currentKeyId()} is in use. ".self::names($failed).' still trust the old key as well ('.implode('; ', $failed).'); rotate again to finish dropping it.');
    }

    /**
     * @param  array<string, mixed>  $json
     * @return string|null null when the app accepted, else a short reason
     */
    private function call(OpsApp $app, string $path, array $json, string $operator): ?string
    {
        try {
            $reply = $this->fleet->send($app, null, 'POST', $path, json: $json, operator: $operator);
        } catch (FleetCallRefused $e) {
            return $e->reason;
        } catch (UntrustedAgentResponse $e) {
            return "answer not trusted: {$e->reason}";
        } catch (ConnectionException) {
            return 'unreachable';
        } catch (RuntimeException $e) {
            return class_basename($e);
        }

        return $reply->successful() ? null : "status {$reply->status}";
    }

    /**
     * @return list<OpsApp>
     */
    private function trustedApps(): array
    {
        return array_values(OpsApp::query()->where('status', AppStatus::Trusted->value)->orderBy('key')->get()->all());
    }

    private function phase(): string
    {
        try {
            return match (true) {
                $this->keys->retiringKeyId() !== null => 'retire',
                $this->keys->pending() !== null => 'resume',
                default => 'start',
            };
        } catch (RuntimeException) {
            return 'resume';
        }
    }

    private function keyProblem(): ?string
    {
        try {
            $key = $this->keys->current();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return $key instanceof KeyPair ? null : 'This console has no signing key: run php artisan ops:keys.';
    }

    private function currentKeyId(): ?string
    {
        try {
            return $this->keys->current()?->keyId();
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @param  list<string>  $reasons  "key: why"
     */
    private static function names(array $reasons): string
    {
        return implode(', ', array_map(static fn (string $reason): string => strstr($reason, ':', true) ?: $reason, $reasons));
    }
}
