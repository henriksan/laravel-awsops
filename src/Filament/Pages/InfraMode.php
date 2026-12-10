<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\GitHub\CurrentMode;
use LaravelAwsOps\GitHub\InfraModeClient;
use LaravelAwsOps\GitHub\InfraModes;
use LaravelAwsOps\GitHub\InfraModeSwitch;
use LaravelAwsOps\GitHub\WorkflowRun;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The infra modes (ops.infra_mode.github.modes_path on the ref) side by
 * side, the current one (mode_path) highlighted, rows where the modes
 * differ emphasised. With Operate and a fresh step-up, "Switch to …"
 * starts the configured workflow with that mode (InfraModeSwitch), after a
 * confirmation listing what changes. The workflow's latest runs are shown
 * below and polled every 15 s while one is running. All GitHub calls are
 * InfraModeClient's; the token never reaches this component's state.
 */
class InfraMode extends OpsPage
{
    use ConfirmsStepUp;

    /** The confirmation's notes. */
    public const string RestartNote = 'The services restart onto their new task sizes (a rolling deployment each).';

    public const string RedisNote = 'Resizing a Redis (node type or replicas) refuses writes for a few seconds while it fails over.';

    public const string LeaveProductionNote = 'Leaving production takes two Terraform applies (the Redis replicas and Multi-AZ first, then the sizes); the workflow runs both.';

    /** Seconds the page keeps polling after starting a switch. */
    public const int PollAfterSwitchSeconds = 120;

    protected string $view = 'ops::pages.infra-mode';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-adjustments-vertical';

    protected static ?string $title = 'Infra mode';

    protected static ?string $slug = 'infra-mode';

    protected static ?int $navigationSort = 11;

    /** When this page last started a switch: it polls for a while after, until the run shows up. */
    public ?int $switchStartedAt = null;

    protected ?bool $canOperate = null;

    protected ?ReadOutcome $modesOutcome = null;

    protected ?ReadOutcome $currentOutcome = null;

    protected ?ReadOutcome $runsOutcome = null;

    public function canOperate(): bool
    {
        return $this->canOperate ??= app(InfraModeSwitch::class)->canOperate();
    }

    /** Why the page reads nothing (not configured, not https, no token), or null. */
    public function unavailableReason(): ?string
    {
        return app(InfraModeClient::class)->unavailableReason();
    }

    public function isConfigured(): bool
    {
        return app(InfraModeClient::class)->isConfigured();
    }

    public function hasToken(): bool
    {
        return app(InfraModeClient::class)->hasToken();
    }

    public function tokenKey(): string
    {
        return InfraModeClient::TokenKey;
    }

    public function repo(): string
    {
        return app(InfraModeClient::class)->repo();
    }

    public function ref(): string
    {
        return app(InfraModeClient::class)->ref();
    }

    public function workflow(): string
    {
        return app(InfraModeClient::class)->workflow();
    }

    public function modesPath(): string
    {
        return app(InfraModeClient::class)->modesPath();
    }

    public function modePath(): string
    {
        return app(InfraModeClient::class)->modePath();
    }

    public function operateRefusal(): string
    {
        return InfraModeSwitch::operateRefusal();
    }

    public function actionsUnlocked(): bool
    {
        return $this->canOperate() && $this->isSteppedUp();
    }

    /**
     * @return ReadOutcome data: InfraModes|null
     */
    public function modes(): ReadOutcome
    {
        return $this->modesOutcome ??= app(InfraModeClient::class)->modes();
    }

    /**
     * @return ReadOutcome data: CurrentMode|null
     */
    public function current(): ReadOutcome
    {
        return $this->currentOutcome ??= app(InfraModeClient::class)->currentMode();
    }

    /**
     * @return ReadOutcome data: list<WorkflowRun>
     */
    public function runs(): ReadOutcome
    {
        return $this->runsOutcome ??= app(InfraModeClient::class)->runs();
    }

    public function currentModeName(): ?string
    {
        $current = $this->current();

        return $current->isOk() && $current->data instanceof CurrentMode ? $current->data->mode : null;
    }

    public function definitions(): ?InfraModes
    {
        $modes = $this->modes();

        return $modes->isOk() && $modes->data instanceof InfraModes ? $modes->data : null;
    }

    /** Polls while a run of the workflow is queued or running, or just after starting one. */
    public function shouldPoll(): bool
    {
        if ($this->unavailableReason() !== null) {
            return false;
        }

        return $this->isRunInProgress()
            || ($this->switchStartedAt !== null && now()->getTimestamp() - $this->switchStartedAt <= self::PollAfterSwitchSeconds);
    }

    public function isRunInProgress(): bool
    {
        $runs = $this->runs();

        if (! $runs->isOk() || ! is_array($runs->data)) {
            return false;
        }

        foreach ($runs->data as $run) {
            if ($run instanceof WorkflowRun && $run->isInProgress()) {
                return true;
            }
        }

        return false;
    }

    public function tokenExpiry(): ?string
    {
        $expiry = app(InfraModeClient::class)->tokenExpiresAt();

        return $expiry === null ? null : $expiry->toDayDateTimeString().' ('.$expiry->diffForHumans().')';
    }

    public function workflowUrl(): string
    {
        return app(InfraModeClient::class)->workflowUrl();
    }

    public function switchModeAction(): Action
    {
        return Action::make('switchMode')
            ->label(fn (array $arguments): string => 'Switch to '.$this->modeLabel(self::argument($arguments, 'mode')))
            ->icon('heroicon-o-arrows-right-left')
            ->color('warning')
            ->size('sm')
            ->visible(fn (): bool => $this->canOperate())
            ->disabled(fn (array $arguments): bool => $this->unavailableReason() !== null || self::argument($arguments, 'mode') === $this->currentModeName())
            ->tooltip(fn (array $arguments): ?string => match (true) {
                $this->unavailableReason() !== null => 'Infra mode cannot be switched from here yet.',
                self::argument($arguments, 'mode') === $this->currentModeName() => 'This is the current mode.',
                default => null,
            })
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Switch the infra mode to '.$this->modeLabel(self::argument($arguments, 'mode')).'?')
            ->modalDescription(fn (array $arguments): HtmlString => $this->confirmation(self::argument($arguments, 'mode')))
            ->modalSubmitActionLabel('Start the switch')
            ->action(function (array $arguments): void {
                abort_unless(static::canAccess(), 403);

                $this->notify(app(InfraModeSwitch::class)->switchTo(self::argument($arguments, 'mode')));
            });
    }

    /**
     * What changes from the current mode to $mode, and the notes.
     */
    public function confirmation(string $mode): HtmlString
    {
        $definitions = $this->definitions();
        $from = $this->currentModeName();
        $changes = $definitions !== null && $from !== null && $definitions->has($from) ? $definitions->changes($from, $mode) : [];

        $html = '<p>Starts the workflow '.e($this->workflow()).' on '.e($this->ref()).' with mode <strong>'.e($mode).'</strong>: it records the mode, applies Terraform and rolls the services. It takes several minutes.</p>';

        if ($definitions !== null && $from !== null && $changes !== []) {
            $html .= '<p style="margin-top:.5rem;font-weight:600">Changes from '.e($definitions->label($from)).':</p><ul style="text-align:left;margin:.25rem 0 0 1rem;list-style:disc">';

            foreach ($changes as $change) {
                $html .= '<li>'.e($change['label']).': '.e($change['from']).' → '.e($change['to']).'</li>';
            }

            $html .= '</ul>';
        } elseif ($from === null) {
            $html .= '<p style="margin-top:.5rem">The current mode is not known, so the changes cannot be listed.</p>';
        }

        $notes = [self::RestartNote];

        foreach ($changes as $change) {
            if (str_contains($change['key'], 'redis')) {
                $notes[] = self::RedisNote;

                break;
            }
        }

        if ($from === 'production') {
            $notes[] = self::LeaveProductionNote;
        }

        $html .= '<p style="margin-top:.5rem;font-weight:600">Notes:</p><ul style="text-align:left;margin:.25rem 0 0 1rem;list-style:disc">';

        foreach ($notes as $note) {
            $html .= '<li>'.e($note).'</li>';
        }

        return new HtmlString($html.'</ul>');
    }

    private function modeLabel(string $mode): string
    {
        return $this->definitions()?->label($mode) ?? $mode;
    }

    private function notify(ActionResult $result): void
    {
        $this->runsOutcome = null;
        $this->currentOutcome = null;
        $this->modesOutcome = null;

        $notification = Notification::make()->body($result->message);

        if ($result->isSucceeded()) {
            $this->switchStartedAt = now()->getTimestamp();
            $notification->title('Switch started')->success();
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
