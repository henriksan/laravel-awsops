<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use InvalidArgumentException;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Actions\NodeActions;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Secrets\ManagedSecret;
use LaravelAwsOps\Secrets\SecretChange;
use LaravelAwsOps\Secrets\SecretEditor;
use LaravelAwsOps\Secrets\SecretSettings;
use LaravelAwsOps\Secrets\SecretsRead;
use LaravelAwsOps\Secrets\SensitiveKeys;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;
use SensitiveParameter;

/**
 * The hosting app's settings secrets (ops.aws.hosting_app, its `secrets`
 * entry), one KEY => value JSON each, edited one key at a time. Only the
 * hosting app's, whichever app the other pages show (ManagedSecret never
 * reads CurrentApp). Needs the Secrets permission; every change also needs
 * a fresh step-up and is audited (SecretEditor).
 *
 * Values of sensitive keys (SensitiveKeys: SECRET, PASSWORD, TOKEN, KEY…,
 * or a URL with credentials) never leave the server: the page shows their
 * mask and there is no "show value"; every other value is shown in full,
 * searchable, and pre-filled by Replace. The component's state holds keys
 * and the VersionId only, never a value: the new value arrives as the
 * argument of saveValue(), straight from the form's field (a password
 * field for a sensitive key), which the browser clears on submit. Each
 * change is guarded by the VersionId read when the page (re)loaded. After
 * a change the page offers the restart that applies it
 * (NodeActions::restartService, which needs Operate).
 */
class Secrets extends OpsPage
{
    use ConfirmsStepUp;

    protected string $view = 'ops::pages.secrets';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-key';

    protected static ?string $title = 'Secrets';

    protected static ?string $slug = 'secrets';

    protected static ?int $navigationSort = 13;

    /** The selected secret's short name (a key of the hosting app's `secrets`). */
    #[Url(as: 'secret')]
    public string $selected = '';

    public string $search = '';

    /** The VersionId read when the page (re)loaded: every change is guarded by it. */
    public ?string $loadedVersionId = null;

    public bool $versionLoaded = false;

    /** The key of the add/replace form; the value is never a property. */
    public string $newKey = '';

    public ?string $formError = null;

    /** The service key to restart after a successful change, or null. */
    public ?string $restartPending = null;

    /** This request's read (the view asks more than once). */
    protected ?ReadOutcome $settingsOutcome = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && ConsolePermission::Secrets->grantedTo();
    }

    public function mount(): void
    {
        $this->selectSecret($this->selected);
    }

    public function updatedSelected(): void
    {
        $this->selectSecret($this->selected);
    }

    /**
     * Switches to one of the hosting app's secrets (anything else: the
     * first one), reads its VersionId and audits the view.
     */
    private function selectSecret(string $key): void
    {
        $options = $this->secretOptions();
        $managed = $options[$key] ?? (array_values($options)[0] ?? null);
        $this->selected = $managed !== null ? $managed->key : '';
        $this->newKey = '';
        $this->formError = null;
        $this->restartPending = null;
        $this->reload();

        app(AuditLog::class)->record(AuditAction::ViewSecrets, $managed?->secretId);
    }

    /** Takes the current version as the one changes are guarded by. */
    public function reload(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->settingsOutcome = null;
        $settings = $this->settings();
        $this->versionLoaded = $settings !== null;
        $this->loadedVersionId = $settings?->versionId;
    }

    /** The hosting app's id, or null when none is configured (or ops.aws is not valid). */
    public function hostingAppId(): ?string
    {
        try {
            return app(AwsApps::class)->hostingApp()?->id;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function managed(): ?ManagedSecret
    {
        return $this->secretOptions()[$this->selected] ?? null;
    }

    /**
     * The hosting app's secrets; none without a hosting app.
     *
     * @return array<string, ManagedSecret>
     */
    public function secretOptions(): array
    {
        try {
            return ManagedSecret::configured(app(AwsApps::class));
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /** The current read, once per request. */
    public function outcome(): ?ReadOutcome
    {
        $managed = $this->managed();

        if ($managed === null) {
            return null;
        }

        return $this->settingsOutcome ??= app(SecretsRead::class)->read($managed);
    }

    private function settings(): ?SecretSettings
    {
        $outcome = $this->outcome();

        return $outcome !== null && $outcome->isOk() && $outcome->data instanceof SecretSettings ? $outcome->data : null;
    }

    public function sensitiveKeys(): SensitiveKeys
    {
        return SensitiveKeys::fromConfig();
    }

    /**
     * The keys matching the search (by key, or by the value of a
     * non-sensitive key: a masked value is never searched), each with its
     * full value or, for a sensitive one, its mask.
     *
     * @return array<string, array{display: string, sensitive: bool}>
     */
    public function rows(): array
    {
        $entries = $this->settings()?->entries($this->sensitiveKeys()) ?? [];
        $search = trim($this->search);

        if ($search === '') {
            return $entries;
        }

        return array_filter($entries, fn (array $entry, string $key): bool => str_contains($key, mb_strtoupper($search))
            || (! $entry['sensitive'] && $entry['display'] !== '(empty)' && mb_stripos($entry['display'], $search) !== false), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The current value of the form's key when that key exists and is not
     * sensitive (Replace pre-fills it); null otherwise.
     */
    public function prefillValue(): ?string
    {
        $key = trim($this->newKey);

        return $key === '' ? null : $this->settings()?->plainValue($key, $this->sensitiveKeys());
    }

    /**
     * Whether the form's value field is a password field: the key looks
     * secret, or it exists with a sensitive value. A new, non-secret key
     * gets a plain text field.
     */
    public function valueFieldIsSecret(): bool
    {
        $key = trim($this->newKey);

        if ($key === '' || $this->sensitiveKeys()->isSensitiveKey($key)) {
            return true;
        }

        $settings = $this->settings();

        return $settings !== null && $settings->has($key) && $this->prefillValue() === null;
    }

    /** The secret changed since the page loaded it: changes are refused until a reload. */
    public function isStale(): bool
    {
        $settings = $this->settings();

        return $settings !== null && $this->versionLoaded && $settings->versionId !== $this->loadedVersionId;
    }

    public function changedAt(): ?string
    {
        $changedAt = $this->settings()?->changedAt;

        return $changedAt === null ? null : $changedAt->toDayDateTimeString().' ('.$changedAt->diffForHumans().')';
    }

    public function actionsUnlocked(): bool
    {
        return $this->isSteppedUp();
    }

    /** Fills the form's key for a replace (and, through prefillValue(), a non-sensitive value). */
    public function editKey(string $key): void
    {
        $this->newKey = SecretEditor::isValidKey($key) ? $key : '';
        $this->formError = null;
    }

    /**
     * Adds or replaces one key. The value comes as this call's argument
     * (never a property, so never in the component's snapshot) and is gone
     * once the call returns.
     */
    public function saveValue(#[SensitiveParameter] string $value = ''): void
    {
        $this->formError = null;
        abort_unless(static::canAccess(), 403);

        $key = trim($this->newKey);

        if (! SecretEditor::isValidKey($key)) {
            $this->formError = 'A key is a capital letter, then capital letters, digits or _ (e.g. MAIL_HOST).';
        }

        $change = app(SecretEditor::class)->set($this->selected, $key, $value, $this->loadedVersionId);
        unset($value);

        $this->settled($change, clearForm: true);
    }

    public function deleteKeyAction(): Action
    {
        return Action::make('deleteKey')
            ->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Delete '.self::argument($arguments, 'key').'?')
            ->modalDescription(fn (array $arguments): string => self::argument($arguments, 'key').' is removed from '.($this->managed()->secretId ?? '').'. The app keeps its current value until it restarts.')
            ->modalSubmitActionLabel('Delete key')
            ->action(function (array $arguments): void {
                abort_unless(static::canAccess(), 403);

                $this->settled(app(SecretEditor::class)->delete($this->selected, self::argument($arguments, 'key'), $this->loadedVersionId));
            });
    }

    public function canRestart(): bool
    {
        return ConsolePermission::Operate->grantedTo();
    }

    public function restartServiceAction(): Action
    {
        return Action::make('restartService')
            ->label(fn (): string => 'Restart '.($this->managed()?->restartServiceName() ?? ''))
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->size('sm')
            ->visible(fn (): bool => $this->restartPending !== null)
            ->disabled(fn (): bool => ! $this->canRestart())
            ->tooltip(fn (): ?string => $this->canRestart() ? null : 'Restarting needs the '.(ConsolePermission::Operate->ability() ?? 'operate').' permission.')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => 'Restart '.($this->managed()?->restartServiceName() ?? '').'?')
            ->modalDescription(fn (): string => 'A rolling restart of '.($this->managed()?->restartServiceName() ?? '').' (ECS UpdateService, force new deployment): its new tasks read the changed settings at start.')
            ->modalSubmitActionLabel('Restart service')
            ->action(function (): void {
                $managed = $this->managed();

                if ($managed === null || $managed->restartServiceKey === null || $this->restartPending !== $managed->restartServiceKey) {
                    return;
                }

                $result = app(NodeActions::class)->restartService($managed->restartServiceKey);

                if ($result->isSucceeded()) {
                    $this->restartPending = null;
                }

                $this->notify($result);
            });
    }

    private function settled(SecretChange $change, bool $clearForm = false): void
    {
        $this->settingsOutcome = null;

        if ($change->result->isSucceeded()) {
            $this->loadedVersionId = $change->versionId;
            $this->versionLoaded = true;
            $this->restartPending = $this->managed()?->restartServiceKey;

            if ($clearForm) {
                $this->newKey = '';
            }
        } elseif ($clearForm) {
            $this->formError ??= $change->result->message;
        }

        $this->notify($change->result);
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

    /**
     * @param  array<string, mixed>  $arguments
     */
    private static function argument(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
