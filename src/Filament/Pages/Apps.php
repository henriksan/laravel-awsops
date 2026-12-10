<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Fleet\AppRegistry;
use LaravelAwsOps\Fleet\ConsoleKeyRotation;
use LaravelAwsOps\Fleet\NewApp;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Signing\AppKeys;
use RuntimeException;

/**
 * The fleet registry: this console ("self", first, with its fingerprint
 * and any rotation in progress), then every paired app with its status,
 * last seen time, pinned fingerprint, scopes and AWS mapping.
 *
 * Seeing the page needs View. Add app (with the one-time code ops:pair
 * printed on the app), Edit scopes, Remove and Rotate console key need the
 * Fleet permission and a fresh step-up, both enforced (and audited) by the
 * services the actions call. Check is a read: a signed v1/health. Nothing
 * remote is called while the page renders.
 */
class Apps extends OpsPage
{
    use ConfirmsStepUp;

    protected string $view = 'ops::pages.apps';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-server-stack';

    protected static ?string $title = 'Apps';

    protected static ?string $slug = 'apps';

    protected static ?int $navigationSort = 95;

    public function canManage(): bool
    {
        return ConsolePermission::Fleet->grantedTo();
    }

    /**
     * Self first, then the registered apps by key.
     *
     * @return list<OpsApp>
     */
    public function entries(): array
    {
        return app(AppRegistry::class)->entries();
    }

    public function consoleKeyId(): ?string
    {
        try {
            return app(AppKeys::class)->current()?->keyId();
        } catch (RuntimeException) {
            return null;
        }
    }

    public function pendingKeyId(): ?string
    {
        try {
            return app(AppKeys::class)->pending()?->keyId();
        } catch (RuntimeException) {
            return null;
        }
    }

    public function retiringKeyId(): ?string
    {
        return app(AppKeys::class)->retiringKeyId();
    }

    public function actionsUnlocked(): bool
    {
        return $this->canManage() && $this->isSteppedUp();
    }

    public function addAppAction(): Action
    {
        return Action::make('addApp')
            ->label('Add app')
            ->icon('heroicon-o-plus')
            ->size('sm')
            ->visible(fn (): bool => $this->canManage())
            ->modalHeading('Add an app')
            ->modalDescription('Pairs the app through the one-time code php artisan ops:pair printed there, and pins the key it answers with. Without ops.aws.apps.{key} the console uses the ECS cluster and services below (without container names) and each log group as its own log source.')
            ->modalSubmitActionLabel('Pair app')
            ->schema([
                TextInput::make('key')->label('Key')->required()->maxLength(40)->helperText('lower-case letters, digits, - and _'),
                TextInput::make('name')->label('Name')->required()->maxLength(100),
                TextInput::make('environment')->label('Environment')->required()->default('production')->maxLength(32),
                TextInput::make('base_url')->label('Base URL')->required()->maxLength(255)->helperText('https://…; plain http only in the local environment'),
                TextInput::make('code')->label('Pairing code (php artisan ops:pair on the app)')->required()->maxLength(32)->autocomplete('off'),
                CheckboxList::make('scopes')->label('Scopes')->options(self::scopeOptions())->default([Scope::Read->value]),
                TextInput::make('aws_cluster')->label('ECS cluster')->maxLength(255),
                TextInput::make('aws_services')->label('ECS services (comma-separated)'),
                TextInput::make('aws_log_groups')->label('Log groups (comma-separated)'),
                TextInput::make('aws_queues')->label('Queues (comma-separated)'),
                TextInput::make('aws_role_arn')->label('Role ARN')->maxLength(255),
            ])
            ->action(function (array $data): void {
                abort_unless(static::canAccess(), 403);

                $code = is_scalar($data['code'] ?? null) ? (string) $data['code'] : '';
                unset($data['code']);

                $this->notify(app(AppRegistry::class)->add(NewApp::fromInput($data), $code));
            });
    }

    public function editScopesAction(): Action
    {
        return Action::make('editScopes')
            ->label('Edit scopes')
            ->icon('heroicon-o-adjustments-horizontal')
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => $this->canManage())
            ->modalHeading(fn (array $arguments): string => 'Scopes of '.self::argument($arguments, 'app'))
            ->fillForm(fn (array $arguments): array => [
                'scopes' => app(AppRegistry::class)->find(self::argument($arguments, 'app'))->scopes ?? [],
            ])
            ->schema([
                CheckboxList::make('scopes')->label('Scopes')->options(self::scopeOptions()),
            ])
            ->modalSubmitActionLabel('Save scopes')
            ->action(function (array $data, array $arguments): void {
                abort_unless(static::canAccess(), 403);

                $scopes = is_array($data['scopes'] ?? null) ? $data['scopes'] : [];

                $this->notify(app(AppRegistry::class)->updateScopes(self::argument($arguments, 'app'), $scopes));
            });
    }

    public function removeAppAction(): Action
    {
        return Action::make('removeApp')
            ->label('Remove')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->size('sm')
            ->visible(fn (): bool => $this->canManage())
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Remove '.self::argument($arguments, 'app').'?')
            ->modalDescription(fn (array $arguments): string => self::argument($arguments, 'app').' is removed from the registry, and the app is told to stop trusting this console. Adding it again needs a new pairing code.')
            ->modalSubmitActionLabel('Remove app')
            ->action(function (array $arguments): void {
                abort_unless(static::canAccess(), 403);

                $this->notify(app(AppRegistry::class)->remove(self::argument($arguments, 'app')));
            });
    }

    public function rotateConsoleKeyAction(): Action
    {
        return Action::make('rotateConsoleKey')
            ->label('Rotate console key')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->size('sm')
            ->visible(fn (): bool => $this->canManage())
            ->requiresConfirmation()
            ->modalHeading('Rotate the console key?')
            ->modalDescription('A new key is introduced to every trusted app, signed with the current one; the console switches once every app accepted it, then each app drops the old key. If an app fails, nothing breaks: rotate again to continue.')
            ->modalSubmitActionLabel('Rotate key')
            ->action(function (): void {
                abort_unless(static::canAccess(), 403);

                $this->notify(app(ConsoleKeyRotation::class)->rotate());
            });
    }

    /** A signed v1/health to one app: a read (View, no step-up). */
    public function check(string $key): void
    {
        abort_unless(static::canAccess(), 403);

        $this->notify(app(AppRegistry::class)->check($key));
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
     * @return array<string, string>
     */
    private static function scopeOptions(): array
    {
        $options = [];

        foreach (Scope::cases() as $scope) {
            $options[$scope->value] = $scope->value;
        }

        return $options;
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
