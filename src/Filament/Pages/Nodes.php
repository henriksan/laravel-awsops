<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Actions\NodeActions;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Ecs\EcsInventory;
use LaravelAwsOps\Ecs\NodeHealth;
use LaravelAwsOps\Ecs\NodeHistorySeries;
use LaravelAwsOps\Ecs\NodeRange;
use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ServiceStatus;
use LaravelAwsOps\Ecs\TaskUsage;
use LaravelAwsOps\Filament\Concerns\ConfirmsStepUp;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;

/**
 * The current app's ECS services and their tasks, polled every 15 s, with
 * their task count and CPU over a range (CloudWatch) and their recent ECS
 * events. The history loads after the first paint (loadHistory, wire:init)
 * and is read from CloudWatch at most once a minute per app and range.
 *
 * Node health (loadHealth, also after the first paint) lists every running
 * task with its CPU and memory now and over the last hour (Container
 * Insights through Logs Insights), and per service its ALB requests,
 * latency and 5xx and whether autoscaling is at its max (NodeHealth, cached
 * a minute per app; refreshHealth at most once a minute per app).
 *
 * Actions (NodeActions) exist only while the page shows the hosting app
 * (ops.aws.hosting_app): with Operate and a step-up taken here (five
 * minutes), a task can be stopped, a service restarted and its autoscaling
 * changed (min and max, each target tracking policy's target value, the
 * desired count now), each after a confirmation and audited. The service
 * the console runs on is never acted on. On any other app the page is
 * read-only and says why.
 */
class Nodes extends OpsPage
{
    use ConfirmsStepUp;
    use ScopedToApp;

    public const string ScalingNote = 'Changes apply now and last until the next infrastructure apply (Terraform or an infra-mode switch), which resets them to its values.';

    public const int HistoryCacheSeconds = 60;

    public const string HistoryCacheKey = 'ops:node-history';

    public const string HealthRefreshLimiterKey = 'ops:node-health-refresh';

    /** The sparkline's line. */
    public const string SparklineColor = '#2563eb';

    /** Chart colours, one per service in configured order. */
    public const array Colors = ['#2563eb', '#16a34a', '#f59e0b', '#9333ea', '#e11d48', '#0891b2'];

    protected string $view = 'ops::pages.nodes';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $title = 'Nodes';

    protected static ?string $slug = 'nodes';

    protected static ?int $navigationSort = 10;

    #[Url]
    public string $range = '1h';

    public bool $historyLoaded = false;

    public bool $healthLoaded = false;

    /** This request's node health read (the view asks more than once). */
    protected ?ReadOutcome $healthOutcome = null;

    /** Per request: the view asks once per task row. */
    protected ?bool $actionsOffered = null;

    public function canOperate(): bool
    {
        return ConsolePermission::Operate->grantedTo();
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

    /** Actions show only on the hosting app's page, to an operator with Operate. */
    public function actionsOffered(): bool
    {
        if ($this->actionsOffered !== null) {
            return $this->actionsOffered;
        }

        $hosting = $this->hostingAppId();

        return $this->actionsOffered = $hosting !== null
            && app(CurrentApp::class)->id() === $hosting
            && $this->canOperate();
    }

    /** Why an operator with Operate sees no actions here; null when they do. */
    public function actionsUnavailableReason(): ?string
    {
        if ($this->actionsOffered() || ! $this->canOperate()) {
            return null;
        }

        $hosting = $this->hostingAppId();

        return $hosting === null
            ? NodeActions::NoHostingApp
            : "Actions are available only for this console's own app ({$hosting}).";
    }

    public function actionsUnlocked(): bool
    {
        return $this->actionsOffered() && $this->isSteppedUp();
    }

    public function stopTaskAction(): Action
    {
        return $this->guarded(Action::make('stopTask'))
            ->label('Stop')
            ->icon('heroicon-o-stop-circle')
            ->color('danger')
            ->modalHeading(fn (array $arguments): string => 'Stop task '.self::argument($arguments, 'task').'?')
            ->modalDescription(fn (array $arguments): string => 'ECS stops task '.self::argument($arguments, 'task').' of '.$this->serviceName($arguments).'. The service starts a replacement. Requests on this task are cut off.')
            ->modalSubmitActionLabel('Stop task')
            ->action(fn (array $arguments) => $this->notify(app(NodeActions::class)->stopServiceTask(self::argument($arguments, 'service'), self::argument($arguments, 'task'))));
    }

    public function restartServiceAction(): Action
    {
        return $this->guarded(Action::make('restartService'))
            ->label('Restart service')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->modalHeading(fn (array $arguments): string => 'Restart '.$this->serviceName($arguments).'?')
            ->modalDescription(fn (array $arguments): string => 'A rolling restart of '.$this->serviceName($arguments).' (ECS UpdateService, force new deployment): ECS starts new tasks on the same task definition and drains the old ones once the new ones are healthy.')
            ->modalSubmitActionLabel('Restart service')
            ->action(fn (array $arguments) => $this->notify(app(NodeActions::class)->restartService(self::argument($arguments, 'service'))));
    }

    public function editCapacityAction(): Action
    {
        return $this->guarded(Action::make('editCapacity'))
            ->label('Edit min/max')
            ->icon('heroicon-o-adjustments-horizontal')
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => 'Autoscaling min and max of '.$this->serviceName($arguments))
            ->modalDescription(self::ScalingNote)
            ->modalSubmitActionLabel('Save min/max')
            ->fillForm(fn (array $arguments): array => ['min' => (int) self::argument($arguments, 'min'), 'max' => (int) self::argument($arguments, 'max')])
            ->schema([
                TextInput::make('min')->label('Min tasks')->integer()->required()->minValue(ScalableTarget::LowestMin)->maxValue(ScalableTarget::HighestMax),
                TextInput::make('max')->label('Max tasks')->integer()->required()->minValue(ScalableTarget::LowestMin)->maxValue(ScalableTarget::HighestMax)->gte('min'),
            ])
            ->action(fn (array $arguments, array $data) => $this->notify(app(NodeActions::class)->setCapacity(self::argument($arguments, 'service'), (int) $data['min'], (int) $data['max'])));
    }

    public function editPolicyTargetAction(): Action
    {
        return $this->guarded(Action::make('editPolicyTarget'))
            ->label('Edit target')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => 'Target value of '.self::argument($arguments, 'policy').' ('.$this->serviceName($arguments).')')
            ->modalDescription('Only the target value changes; the metric and cooldowns stay as they are. '.self::ScalingNote)
            ->modalSubmitActionLabel('Save target')
            ->fillForm(fn (array $arguments): array => ['target' => self::argument($arguments, 'target')])
            ->schema([
                TextInput::make('target')->label('Target value')->numeric()->required()->rules(['gt:0', 'max:1000000']),
            ])
            ->action(fn (array $arguments, array $data) => $this->notify(app(NodeActions::class)->setPolicyTarget(self::argument($arguments, 'service'), self::argument($arguments, 'policy'), (float) $data['target'])));
    }

    public function setDesiredAction(): Action
    {
        return $this->guarded(Action::make('setDesired'))
            ->label('Set desired now')
            ->icon('heroicon-o-calculator')
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => 'Desired task count of '.$this->serviceName($arguments))
            ->modalDescription('ECS starts or stops tasks to reach this count now; autoscaling may move it again within min and max. '.self::ScalingNote)
            ->modalSubmitActionLabel('Set desired count')
            ->fillForm(fn (array $arguments): array => ['desired' => (int) self::argument($arguments, 'desired')])
            ->schema(fn (array $arguments): array => [
                TextInput::make('desired')->label('Desired tasks')->integer()->required()
                    ->minValue((int) self::argument($arguments, 'min'))
                    ->maxValue((int) self::argument($arguments, 'max'))
                    ->helperText('Between '.self::argument($arguments, 'min').' and '.self::argument($arguments, 'max').' (min and max).'),
            ])
            ->action(fn (array $arguments, array $data) => $this->notify(app(NodeActions::class)->setDesiredCount(self::argument($arguments, 'service'), (int) $data['desired'])));
    }

    /**
     * Visible on the hosting app's page with Operate, confirmed in a modal,
     * disabled with a tooltip on the console's own service. NodeActions
     * checks all of it again.
     */
    private function guarded(Action $action): Action
    {
        return $action
            ->size('sm')
            ->visible(fn (): bool => $this->actionsOffered())
            ->disabled(fn (array $arguments): bool => $this->isSelf(self::argument($arguments, 'service')))
            ->tooltip(fn (array $arguments): ?string => $this->isSelf(self::argument($arguments, 'service')) ? 'Not from here: the console runs on this service.' : null)
            ->requiresConfirmation();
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

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function serviceName(array $arguments): string
    {
        $key = self::argument($arguments, 'service');

        return $this->app()?->services[$key]['service'] ?? $key;
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    public function app(): ?AwsApp
    {
        return app(CurrentApp::class)->app();
    }

    /** Whether this service is the one the console runs on. */
    public function isSelf(string $key): bool
    {
        $app = $this->app();

        return $app !== null && EcsInventory::isSelf($app, $key);
    }

    /**
     * @return ReadOutcome|null data: list<ServiceStatus>; null without an app
     */
    public function inventory(): ?ReadOutcome
    {
        return $this->reads()->inventory()?->services();
    }

    /**
     * The services' autoscaling, read with the inventory (only when that
     * read worked).
     *
     * @return ReadOutcome|null data: array<string, ScalableTarget>
     */
    public function scaling(): ?ReadOutcome
    {
        return $this->reads()->scaling()?->all();
    }

    public function loadHealth(): void
    {
        $this->healthLoaded = true;
    }

    /**
     * Null until loadHealth ran or without an app; the report cached for
     * everyone (NodeHealth, a minute) otherwise.
     *
     * @return ReadOutcome|null data: NodeHealthReport
     */
    public function health(): ?ReadOutcome
    {
        if (! $this->healthLoaded) {
            return null;
        }

        return $this->healthOutcome ??= $this->reads()->nodeHealth()?->cached();
    }

    /**
     * Reads the node health again, unless anyone did for this app in the
     * last NodeHealth::CacheSeconds (Logs Insights bills every query).
     */
    public function refreshHealth(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->healthLoaded = true;
        $health = $this->reads()->nodeHealth();
        $app = $this->app();

        if ($health === null || $app === null) {
            return;
        }

        $key = self::HealthRefreshLimiterKey.':'.$app->id;

        $refreshed = RateLimiter::attempt($key, 1, function () use ($health): void {
            $this->healthOutcome = $health->read();
        }, NodeHealth::CacheSeconds);

        if (! $refreshed) {
            Notification::make()
                ->title('Refreshed recently')
                ->body('Logs Insights bills every query, so node health is read at most once a minute. Try again in '.RateLimiter::availableIn($key).' s.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()->title('Refreshed')->body('Read from ECS, Container Insights and CloudWatch just now.')->success()->send();
    }

    /** The Container Insights log group node health reads, or null. */
    public function healthLogGroup(): ?string
    {
        $app = $this->app();

        return $app === null ? null : NodeHealth::logGroup($app);
    }

    /**
     * The CPU sparkline of a task in Chart.js form.
     *
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>}
     */
    public function sparkline(TaskUsage $usage): array
    {
        return [
            'labels' => $usage->minuteLabels(),
            'datasets' => [[
                'label' => 'CPU %',
                'data' => $usage->cpuSeries(),
                'borderColor' => self::SparklineColor,
                'backgroundColor' => self::SparklineColor,
                'borderWidth' => 1.5,
                'pointRadius' => 0,
                'spanGaps' => true,
                'tension' => 0.2,
            ]],
        ];
    }

    public static function percent(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 1).' %';
    }

    public function loadHistory(): void
    {
        $this->historyLoaded = true;
    }

    public function updatedRange(): void
    {
        $this->range = NodeRange::fromInput($this->range)->value;
    }

    public function nodeRange(): NodeRange
    {
        return NodeRange::fromInput($this->range);
    }

    /**
     * @return array<string, string> value => label
     */
    public function rangeOptions(): array
    {
        $options = [];

        foreach (NodeRange::cases() as $range) {
            $options[$range->value] = $range->label();
        }

        return $options;
    }

    /**
     * Null until loadHistory ran or without an app. A successful read is
     * kept for a minute per app and range; a failure is read again on the
     * next poll.
     *
     * @return ReadOutcome|null data: NodeHistorySeries
     */
    public function history(): ?ReadOutcome
    {
        $app = $this->app();
        $history = $this->reads()->nodeHistory();

        if (! $this->historyLoaded || $app === null || $history === null) {
            return null;
        }

        $range = $this->nodeRange();
        $key = self::HistoryCacheKey.':'.$app->id.':'.$range->value;

        $cached = Cache::get($key);

        if ($cached instanceof NodeHistorySeries) {
            return ReadOutcome::ok($cached);
        }

        $outcome = $history->read($range);

        if ($outcome->isOk()) {
            Cache::put($key, $outcome->data, self::HistoryCacheSeconds);
        }

        return $outcome;
    }

    /**
     * The Chart.js data of the two history charts.
     *
     * @return array{tasks: array{labels: list<string>, datasets: list<array<string, mixed>>}, cpu: array{labels: list<string>, datasets: list<array<string, mixed>>}}
     */
    public function historyCharts(NodeHistorySeries $series): array
    {
        $labels = array_map(fn ($bucket): string => $bucket->format('H:i'), $series->buckets);
        $tasks = [];
        $cpu = [];
        $index = 0;

        foreach ($series->labels as $key => $label) {
            $color = self::Colors[$index % count(self::Colors)];
            $tasks[] = self::line($label, $series->tasks[$key] ?? [], $color, stepped: true);
            $cpu[] = self::line($label, $series->cpu[$key] ?? [], $color);
            $index++;
        }

        return [
            'tasks' => ['labels' => $labels, 'datasets' => $tasks],
            'cpu' => ['labels' => $labels, 'datasets' => $cpu],
        ];
    }

    /**
     * @param  list<?float>  $values
     * @return array<string, mixed>
     */
    private static function line(string $label, array $values, string $color, bool $stepped = false): array
    {
        return ['label' => $label, 'data' => $values, 'borderColor' => $color, 'backgroundColor' => $color, 'spanGaps' => true, 'pointRadius' => 0, 'tension' => $stepped ? 0 : 0.2, 'stepped' => $stepped];
    }
}
