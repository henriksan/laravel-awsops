<?php

declare(strict_types=1);

namespace LaravelAwsOps\Secrets;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Aws\AwsResolver;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use SensitiveParameter;
use Throwable;

/**
 * The Secrets page's writes, one key per change, on the hosting app's own
 * settings secrets only (ManagedSecret), guarded and audited like the
 * Nodes actions: the Secrets permission, a secret of the hosting app, a
 * valid key name and a step-up from the last five minutes. Each change
 * re-reads the secret and refuses when its VersionId is no longer the one
 * the page loaded (someone changed it meanwhile), then writes the whole
 * JSON with that one key added, replaced or removed
 * (AwsResolver::hostingOperations()->writeSecret).
 *
 * The audit row (Refused, or Pending then Succeeded/Failed) carries the
 * secret, the key, the kind of change and the versions: never the value,
 * not even masked. A key name that fails validation is not recorded either
 * (it might be a value pasted into the wrong field).
 */
final class SecretEditor
{
    public const string KeyPattern = '/^[A-Z][A-Z0-9_]*$/';

    public const int MaxKeyLength = 128;

    public const string ConflictMessage = 'This secret changed since the page loaded it. Reload to see the current keys, then make the change again.';

    public const string NotEditable = 'That secret is not editable here.';

    public function __construct(
        private readonly SecretsRead $read,
        private readonly AwsResolver $resolver,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
        private readonly Operators $operators,
        private readonly AwsApps $apps,
    ) {}

    public function canEdit(?Authenticatable $operator = null): bool
    {
        return ConsolePermission::Secrets->grantedTo($operator);
    }

    public static function isValidKey(string $key): bool
    {
        return strlen($key) <= self::MaxKeyLength && preg_match(self::KeyPattern, $key) === 1;
    }

    /** The hosting app's secret named $secretKey, or null (none, or ops.aws is not valid). */
    public function secret(string $secretKey): ?ManagedSecret
    {
        try {
            return ManagedSecret::find($this->apps, $secretKey);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Adds $key or replaces its value.
     */
    public function set(string $secretKey, string $key, #[SensitiveParameter] string $value, ?string $expectedVersionId): SecretChange
    {
        $change = null;

        return $this->perform(AuditAction::SecretSet, $secretKey, $key, $expectedVersionId,
            build: function (SecretSettings $settings) use ($key, $value, &$change): string {
                $change = $settings->has($key) ? 'replaced' : 'added';

                return $settings->withValue($key, $value);
            },
            change: function () use (&$change): string {
                return (string) $change;
            },
            done: fn (string $secretId): string => "{$key} saved in {$secretId}.",
        );
    }

    public function delete(string $secretKey, string $key, ?string $expectedVersionId): SecretChange
    {
        return $this->perform(AuditAction::SecretDelete, $secretKey, $key, $expectedVersionId,
            build: fn (SecretSettings $settings): string|ActionResult => $settings->has($key)
                ? $settings->without($key)
                : ActionResult::refused("{$key} is not in this secret (any more)."),
            change: fn (): string => 'deleted',
            done: fn (string $secretId): string => "{$key} deleted from {$secretId}.",
        );
    }

    /**
     * @param  Closure(SecretSettings): (string|ActionResult)  $build  the new SecretString, or a refusal
     * @param  Closure(): string  $change  added/replaced/deleted, for the audit (after build)
     * @param  Closure(string): string  $done
     */
    private function perform(AuditAction $action, string $secretKey, string $key, ?string $expectedVersionId, Closure $build, Closure $change, Closure $done): SecretChange
    {
        $operator = $this->operators->current();
        $canEdit = $this->canEdit($operator);
        $secret = $this->secret($secretKey);
        $validKey = self::isValidKey($key);
        $secretId = $secret !== null ? $secret->secretId : '(not allowed)';
        $details = ['secret' => $secretId, 'key' => $validKey ? $key : '(invalid)', 'version_read' => $expectedVersionId];
        $target = $secretId.' '.$details['key'];

        $refusal = match (true) {
            ! $canEdit => 'This needs the '.(ConsolePermission::Secrets->ability() ?? 'secrets').' permission.',
            $secret === null => self::NotEditable,
            ! $validKey => 'A key is a capital letter, then capital letters, digits or _ (at most '.self::MaxKeyLength.' characters).',
            default => null,
        };

        if ($refusal === null) {
            try {
                $this->stepUp->ensure($operator);
            } catch (StepUpRequired $exception) {
                $refusal = $exception->getMessage();
            }
        }

        $secretString = null;

        if ($refusal === null) {
            $current = $this->read->read($secret);

            if (! $current->isOk()) {
                $refusal = (string) $current->message;
            } elseif (! $current->data instanceof SecretSettings || $current->data->versionId !== $expectedVersionId) {
                $refusal = self::ConflictMessage;
                $details['version_current'] = $current->data instanceof SecretSettings ? $current->data->versionId : null;
            } else {
                $built = $build($current->data);

                if ($built instanceof ActionResult) {
                    $refusal = $built->message;
                } elseif (strlen($built) > SecretSettings::MaxBytes) {
                    $refusal = 'The secret would exceed the '.SecretSettings::MaxBytes.' bytes AWS stores.';
                } else {
                    $secretString = $built;
                    $details['change'] = $change();
                }
            }
        }

        $operations = $secretString !== null ? $this->resolver->hostingOperations() : null;

        if ($refusal !== null || $operations === null) {
            $refusal ??= 'Nothing to change.';
            $this->audit->record($action, $target, [...$details, 'refusal' => $refusal], AuditStatus::Refused, stepUpMethod: $this->stepUp->method($operator));

            return new SecretChange(ActionResult::refused($refusal));
        }

        $entry = $this->audit->record($action, $target, $details, AuditStatus::Pending, stepUpMethod: $this->stepUp->method($operator));

        try {
            $outcome = $operations->writeSecret($secret->secretId, $secretString);
        } catch (Throwable $exception) {
            report($exception);
            $this->audit->settle($entry, AuditStatus::Failed);

            return new SecretChange(ActionResult::failed('The call failed unexpectedly: '.class_basename($exception).'.'));
        }

        unset($secretString);
        $versionId = $outcome->isOk() && is_string($outcome->data) ? $outcome->data : null;

        $this->audit->settle($entry, $outcome->isOk() ? AuditStatus::Succeeded : AuditStatus::Failed);

        return $outcome->isOk()
            ? new SecretChange(ActionResult::succeeded($done($secret->secretId)), $versionId)
            : new SecretChange(ActionResult::failed((string) $outcome->message));
    }
}
