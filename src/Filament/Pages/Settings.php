<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Notifications\Notification;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\Settings\OpsSettings;
use LaravelAwsOps\Settings\SettingDefinition;
use LaravelAwsOps\Settings\SettingsEditor;
use LaravelAwsOps\Settings\SettingsOverlay;
use SensitiveParameter;

/**
 * Infra mode, telemetry, APM and agent limits, changed here instead of in
 * config/env (OpsSettings; a value set here wins, and every process picks
 * it up within SettingsOverlay::CheckSeconds). Needs the Settings
 * permission; every change also needs a fresh step-up and is audited
 * (SettingsEditor). Each value shows where it comes from, and Reset puts
 * the config value back. The infra mode GitHub token is write-only: the
 * page shows whether one is set and when it expires, never its value, and
 * the value reaches the server only as saveToken()'s argument.
 */
class Settings extends OpsPage
{
    use ConfirmsStepUp;

    protected string $view = 'ops::pages.settings';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $title = 'Settings';

    protected static ?string $slug = 'settings';

    protected static ?int $navigationSort = 14;

    /** @var array<string, string> field id (config key with "." as "__") => entered text */
    public array $inputs = [];

    public ?string $formError = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && ConsolePermission::Settings->grantedTo();
    }

    public function mount(): void
    {
        $this->fillInputs();
    }

    /** @return array<string, list<SettingDefinition>> group => its settings */
    public function groups(): array
    {
        $groups = array_fill_keys(OpsSettings::Groups, []);

        foreach (OpsSettings::definitions() as $definition) {
            $groups[$definition->group][] = $definition;
        }

        return $groups;
    }

    public static function fieldId(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    /** Whether the value comes from this page (else from config/env). */
    public function isStored(string $key): bool
    {
        return array_key_exists($key, app(OpsSettings::class)->stored());
    }

    public function current(SettingDefinition $definition): string
    {
        return OpsSettings::display($definition, config($definition->key));
    }

    public function actionsUnlocked(): bool
    {
        return app(SettingsEditor::class)->canEdit() && $this->isSteppedUp();
    }

    public function hasToken(): bool
    {
        return app(InfraModeClient::class)->hasToken();
    }

    public function tokenExpiry(): ?string
    {
        $expiry = app(InfraModeClient::class)->tokenExpiresAt();

        return $expiry === null ? null : $expiry->toDayDateTimeString().' ('.$expiry->diffForHumans().')';
    }

    /** Saves the group's fields whose text differs from the value in force. */
    public function save(string $group): void
    {
        abort_unless(static::canAccess(), 403);
        $this->formError = null;
        $changed = [];

        foreach ($this->groups()[$group] ?? [] as $definition) {
            $input = trim($this->inputs[self::fieldId($definition->key)] ?? '');

            if ($input !== $this->current($definition)) {
                $changed[$definition->key] = $input;
            }
        }

        if ($changed === []) {
            $this->notify(ActionResult::succeeded('Nothing changed.'));

            return;
        }

        $this->settled(app(SettingsEditor::class)->save($changed));
    }

    public function resetKey(string $key): void
    {
        abort_unless(static::canAccess(), 403);
        $this->formError = null;
        $this->settled(app(SettingsEditor::class)->reset($key));
    }

    /**
     * Stores the GitHub token. It arrives as this call's argument (never a
     * property, so never in the component's snapshot) and is gone once the
     * call returns.
     */
    public function saveToken(#[SensitiveParameter] string $token = ''): void
    {
        abort_unless(static::canAccess(), 403);
        $this->formError = null;
        $result = app(SettingsEditor::class)->setToken($token);
        unset($token);
        $this->settled($result);
    }

    public function clearToken(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->settled(app(SettingsEditor::class)->clearToken());
    }

    private function settled(ActionResult $result): void
    {
        if (! $result->isSucceeded()) {
            $this->formError = $result->message;
        }

        // This request sees the change at once; other processes within CheckSeconds.
        SettingsOverlay::apply(app());
        $this->fillInputs();
        $this->notify($result);
    }

    /** Every field shows the value now in force. */
    private function fillInputs(): void
    {
        $this->inputs = [];

        foreach (OpsSettings::definitions() as $definition) {
            $this->inputs[self::fieldId($definition->key)] = $this->current($definition);
        }
    }

    private function notify(ActionResult $result): void
    {
        $notification = Notification::make()->body($result->message);

        if ($result->isSucceeded()) {
            $notification->title('Done')->success();
        } else {
            $notification->title($result->status === AuditStatus::Refused ? 'Refused' : 'Failed')->danger()->persistent();
        }

        $notification->send();
    }
}
