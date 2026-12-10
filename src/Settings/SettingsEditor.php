<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Security\StepUpRequired;
use SensitiveParameter;
use Throwable;

/**
 * Every change made on the Settings page: the Settings permission, a fresh
 * step-up, then one audit entry (settings.change) with each key's old and
 * new value. The infra mode token is the exception to "values": it is
 * recorded as set or cleared, never its value. Refusals are audited too.
 */
final class SettingsEditor
{
    public const string TokenAuditKey = 'infra_mode.github_token';

    public function __construct(
        private readonly OpsSettings $settings,
        private readonly SettingsStore $store,
        private readonly StepUp $stepUp,
        private readonly AuditLog $audit,
        private readonly Operators $operators,
    ) {}

    public function canEdit(?Authenticatable $operator = null): bool
    {
        return ConsolePermission::Settings->grantedTo($operator);
    }

    public static function permissionRefusal(): string
    {
        return 'Changing settings needs the '.(ConsolePermission::Settings->ability() ?? 'settings').' permission.';
    }

    /**
     * Stores the entered values of the changed keys (unknown keys refused).
     *
     * @param  array<string, string>  $inputs  config key => entered text
     */
    public function save(array $inputs): ActionResult
    {
        $parsed = [];
        $changes = [];
        $refusal = $this->refusal();

        foreach ($inputs as $key => $input) {
            if ($refusal !== null) {
                break;
            }

            $definition = OpsSettings::definition($key);

            if ($definition === null) {
                $refusal = "{$key} cannot be changed here.";

                break;
            }

            try {
                $parsed[$key] = OpsSettings::parse($definition, $input);
            } catch (InvalidArgumentException $exception) {
                $refusal = $exception->getMessage();

                break;
            }

            $changes[$key] = [
                'from' => OpsSettings::display($definition, config($key)),
                'to' => OpsSettings::display($definition, $parsed[$key]),
            ];
        }

        return $this->apply($refusal, ['changes' => $changes], fn () => $this->settings->put($parsed),
            count($parsed) === 1 ? 'Saved '.array_key_first($parsed).'.' : 'Saved '.count($parsed).' settings.');
    }

    /** Removes a stored value: config/env applies again. */
    public function reset(string $key): ActionResult
    {
        $definition = OpsSettings::definition($key);
        $refusal = $this->refusal() ?? ($definition === null ? "{$key} cannot be changed here." : null);
        $details = $definition === null ? ['changes' => []] : ['changes' => [$key => ['from' => OpsSettings::display($definition, config($key)), 'to' => '(config default)']]];

        return $this->apply($refusal, $details, fn () => $this->settings->forget($key), "{$key} uses its config value again.");
    }

    /** Stores the infra mode GitHub token; it is never read back or recorded. */
    public function setToken(#[SensitiveParameter] string $token): ActionResult
    {
        $token = trim($token);
        $refusal = $this->refusal() ?? match (true) {
            $token === '' => 'Enter a token.',
            strlen($token) > 1024 || preg_match('/^[\x21-\x7e]+\z/', $token) !== 1 => 'That does not look like a GitHub token.',
            default => null,
        };

        return $this->apply($refusal, ['changes' => [self::TokenAuditKey => 'set']], fn () => $this->store->set(InfraModeClient::TokenKey, $token), 'GitHub token saved.');
    }

    public function clearToken(): ActionResult
    {
        return $this->apply($this->refusal(), ['changes' => [self::TokenAuditKey => 'cleared']], fn () => $this->store->forget(InfraModeClient::TokenKey), 'GitHub token removed.');
    }

    private function refusal(): ?string
    {
        $operator = $this->operators->current();

        if ($operator === null || ! $this->canEdit($operator)) {
            return self::permissionRefusal();
        }

        try {
            $this->stepUp->ensure($operator);
        } catch (StepUpRequired $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  callable(): void  $write
     */
    private function apply(?string $refusal, array $details, callable $write, string $done): ActionResult
    {
        $operator = $this->operators->current();

        if ($refusal !== null) {
            $this->audit->record(AuditAction::SettingsChange, 'settings', [...$details, 'refusal' => $refusal], AuditStatus::Refused, $operator);

            return ActionResult::refused($refusal);
        }

        $entry = $this->audit->record(AuditAction::SettingsChange, 'settings', $details, AuditStatus::Pending, $operator, $this->stepUp->method($operator));

        try {
            $write();
        } catch (Throwable $exception) {
            report($exception);
            $this->audit->settle($entry, AuditStatus::Failed);

            return ActionResult::failed('The settings could not be stored: '.class_basename($exception).'.');
        }

        $this->audit->settle($entry, AuditStatus::Succeeded);

        return ActionResult::succeeded($done);
    }
}
