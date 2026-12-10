<x-filament-panels::page>
    @include('ops::partials.styles')
    <style>
        .io-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 28rem), 1fr)); gap: 1.5rem; }
        .io-switch { display: inline-flex; gap: .125rem; padding: .25rem; border-radius: .6rem; border: 1px solid rgba(127,127,127,.22); background: rgba(127,127,127,.04); }
        .io-switch button { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; padding: .3rem .7rem; border-radius: .4rem; opacity: .75; }
        .io-switch button:hover { opacity: 1; background: rgba(127,127,127,.1); }
        .io-switch button.io-switch-on { opacity: 1; background: #2563eb; color: #fff; }
    </style>

    @php($notConfigured = $this->notConfigured())

    @if ($notConfigured !== null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured])
    @else
    <div wire:poll.15s wire:init="loadHistory" class="io-stack">
        @if ($this->actionsOffered())
            <x-filament::section collapsible persist-collapsed collapse-id="ops-nodes-actions">
                <x-slot name="heading">Node actions</x-slot>
                @if ($this->actionsUnlocked())
                    <div class="io-row">
                        <x-filament::badge color="warning">Unlocked</x-filament::badge>
                        <span>Stopping tasks, restarting services and changing autoscaling work for five minutes from your step-up. Each one asks for confirmation and is audited.</span>
                    </div>
                @else
                    @include('ops::partials.step-up', ['message' => 'Stopping tasks, restarting services and changing autoscaling need a step-up:'])
                @endif
            </x-filament::section>
        @elseif ($actionsUnavailable = $this->actionsUnavailableReason())
            <x-filament::section>
                <span class="io-muted" data-node-actions-unavailable>{{ $actionsUnavailable }}</span>
            </x-filament::section>
        @endif

        {{-- Node health: every running task's CPU and memory (Container Insights), per service its ALB traffic and autoscaling (NodeHealth, cached a minute). --}}
        <x-filament::section collapsible persist-collapsed collapse-id="ops-nodes-health">
            <x-slot name="heading">Node health</x-slot>
            <x-slot name="afterHeader">
                <x-filament::button size="sm" color="gray" icon="heroicon-o-arrow-path" wire:click="refreshHealth" wire:loading.attr="disabled" wire:target="refreshHealth">Refresh</x-filament::button>
            </x-slot>
            <div wire:init="loadHealth" class="io-stack">
                @php($health = $this->health())

                @if ($health === null)
                    <span class="io-muted">Loading node health…</span>
                @elseif (! $health->isOk())
                    @include('ops::partials.read-state', ['outcome' => $health])
                @else
                    @php($report = $health->data)
                    <div class="io-row">
                        <span class="io-muted" data-node-health-as-of>
                            Data as of {{ $report->at->format('M j, Y, H:i:s') }} UTC ({{ $report->at->diffForHumans() }}) · last {{ $report->windowMinutes }} minutes · read at most once a minute; Refresh reads again.
                        </span>
                    </div>

                    @foreach (array_filter([$report->usageProblem, $report->trafficProblem, $report->scalingProblem]) as $problem)
                        @include('ops::partials.read-state', ['outcome' => $problem])
                    @endforeach

                    @if ($report->usageProblem === null && $report->taskCount() > 0 && $report->hasNoUsage())
                        <div class="io-row">
                            <x-filament::badge color="gray">No records yet</x-filament::badge>
                            <span class="io-muted">Container Insights has no task events in {{ $this->healthLogGroup() ?? '—' }} for the last {{ $report->windowMinutes }} minutes: it is off for the cluster, or the tasks just started.</span>
                        </div>
                    @elseif ($report->usagePartial)
                        <div class="io-row">
                            <x-filament::badge color="warning">Partial</x-filament::badge>
                            <span class="io-muted">Logs Insights did not finish in time; the figures may miss some minutes.</span>
                        </div>
                    @endif

                    <div class="io-scroll">
                        <table class="io-table" data-node-health-services>
                            <thead>
                                <tr><th>Service</th><th>Tasks</th><th>Requests / min</th><th>p95 latency</th><th>Avg latency</th><th>Target 5xx</th><th>Autoscaling</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($report->services as $service)
                                    <tr>
                                        <td>{{ $service->label }} <span class="io-mono io-muted">{{ $service->name }}</span></td>
                                        <td>{{ $service->running }}/{{ $service->desired }}</td>
                                        @if ($service->traffic)
                                            <td title="{{ number_format($service->traffic->requests) }} requests in {{ $service->traffic->windowMinutes }} minutes">{{ number_format($service->traffic->requestsPerMinute(), 1) }}</td>
                                            <td>{{ $service->traffic->p95Seconds === null ? '—' : number_format($service->traffic->p95Seconds * 1000).' ms' }}</td>
                                            <td>{{ $service->traffic->averageSeconds === null ? '—' : number_format($service->traffic->averageSeconds * 1000).' ms' }}</td>
                                            <td @style(['color: #e11d48; font-weight: 600' => $service->traffic->target5xx > 0])>{{ number_format($service->traffic->target5xx) }}</td>
                                        @else
                                            <td class="io-muted" colspan="4">—</td>
                                        @endif
                                        <td>
                                            @if ($service->max === null)
                                                <span class="io-muted">—</span>
                                            @else
                                                <span class="io-row">
                                                    <span>{{ $service->desired }} of max {{ $service->max }}</span>
                                                    @if ($service->atMaxCapacity())
                                                        <x-filament::badge color="danger">at max capacity</x-filament::badge>
                                                    @endif
                                                    @if ($service->lastAtMaxCapacity)
                                                        <span class="io-muted" data-at-max-since title="{{ $service->lastAtMaxCapacity->toIso8601String() }}">wanted more {{ $service->lastAtMaxCapacity->diffForHumans() }}</span>
                                                    @endif
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($report->loadBalancer5xx !== null)
                        <p class="io-muted">ALB 5xx (all services, from the load balancer itself): <strong @style(['color: #e11d48' => $report->loadBalancer5xx > 0])>{{ number_format($report->loadBalancer5xx) }}</strong> in the last {{ $report->windowMinutes }} minutes.</p>
                    @endif

                    <div class="io-scroll">
                        <table class="io-table" data-node-health-tasks>
                            <thead>
                                <tr><th></th><th>Service</th><th>Node</th><th>Uptime</th><th>CPU now</th><th>CPU avg / max</th><th>CPU (last {{ $report->windowMinutes }} min)</th><th>Memory now / max</th><th>Size</th><th>Revision</th><th>Health</th></tr>
                            </thead>
                            <tbody>
                                @forelse ($report->services as $service)
                                    @foreach ($service->tasks as $node)
                                        @php($usage = $node->usage)
                                        @php($level = $node->level())
                                        <tr data-node-level="{{ $level->value }}">
                                            <td><x-filament::badge :color="$level->color()">{{ $level->value }}</x-filament::badge></td>
                                            <td>{{ $service->label }}</td>
                                            <td class="io-mono" title="{{ $node->task->id }}">{{ $node->shortId() }}<br><span class="io-muted">{{ $node->task->privateIp ?? '—' }} · {{ $node->task->availabilityZone ?? '—' }}</span></td>
                                            <td title="{{ $node->task->startedAt?->toIso8601String() }}">{{ $node->uptime($report->at) ?? '—' }}</td>
                                            <td><x-filament::badge :color="\LaravelAwsOps\Ecs\HealthLevel::fromPercent($usage?->cpuNow())->color()">{{ $this->percent($usage?->cpuNow()) }}</x-filament::badge></td>
                                            <td>{{ $this->percent($usage?->cpuAverage()) }} / {{ $this->percent($usage?->cpuMax()) }}</td>
                                            <td style="min-width: 9rem;">
                                                @if ($usage !== null && count($usage->minutes) > 1)
                                                    @php($sparkline = $this->sparkline($usage))
                                                    @php($sparklineOptions = [
                                                        'maintainAspectRatio' => false,
                                                        'plugins' => ['legend' => ['display' => false]],
                                                        'scales' => ['x' => ['display' => false], 'y' => ['display' => false, 'min' => 0, 'suggestedMax' => 100]],
                                                    ])
                                                    <div wire:key="ops-sparkline-{{ md5($node->task->id.json_encode($sparkline)) }}" style="height: 2.25rem;">
                                                        <div
                                                            x-load
                                                            x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
                                                            wire:ignore
                                                            x-data="chart({ cachedData: @js($sparkline), options: @js($sparklineOptions), type: 'line' })"
                                                            class="fi-wi-chart-canvas-ctn"
                                                            style="height: 100%;"
                                                        >
                                                            <canvas x-ref="canvas" role="img" aria-label="CPU % of task {{ $node->task->id }}" style="width: 100%; height: 100%;"></canvas>
                                                            <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
                                                            <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
                                                            <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
                                                            <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
                                                        </div>
                                                    </div>
                                                @else
                                                    <span class="io-muted">—</span>
                                                @endif
                                            </td>
                                            <td><x-filament::badge :color="\LaravelAwsOps\Ecs\HealthLevel::fromPercent($usage?->memoryNow())->color()">{{ $this->percent($usage?->memoryNow()) }}</x-filament::badge> / {{ $this->percent($usage?->memoryMax()) }}</td>
                                            <td>{{ $node->task->size() ?? '—' }}</td>
                                            <td class="io-mono">{{ $node->task->revision ?? '—' }}</td>
                                            <td>
                                                <x-filament::badge :color="$node->task->isHealthy() ? 'success' : ($node->task->healthStatus === 'UNHEALTHY' ? 'danger' : 'gray')">{{ strtolower($node->task->healthStatus) }}</x-filament::badge>
                                            </td>
                                        </tr>
                                    @endforeach
                                @empty
                                    <tr><td colspan="11" class="io-muted">No services.</td></tr>
                                @endforelse
                                @if ($report->services !== [] && $report->taskCount() === 0)
                                    <tr><td colspan="11" class="io-muted">No running tasks.</td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                    <p class="io-muted">
                        CPU % = CpuUtilized / CpuReserved and memory % = MemoryUtilized / MemoryReserved of the task's Container Insights events, a point a minute; "now" is the newest minute written (a minute or two back).
                        Red from {{ (int) \LaravelAwsOps\Ecs\HealthLevel::CriticalPercent }} %, amber from {{ (int) \LaravelAwsOps\Ecs\HealthLevel::WarningPercent }} % (CPU or memory now).
                    </p>
                @endif
            </div>
        </x-filament::section>

        {{-- History: task count and CPU per service over the chosen range (CloudWatch). --}}
        <x-filament::section collapsible collapsed persist-collapsed collapse-id="ops-nodes-history">
            <x-slot name="heading">History</x-slot>
            <div class="io-stack">
                <div class="io-row" style="justify-content: flex-end;">
                    <div class="io-switch" role="group" aria-label="Range">
                        @foreach ($this->rangeOptions() as $value => $label)
                            <button
                                type="button"
                                wire:click="$set('range', @js($value))"
                                title="{{ $label }}"
                                aria-pressed="{{ $value === $this->nodeRange()->value ? 'true' : 'false' }}"
                                @class(['io-switch-on' => $value === $this->nodeRange()->value])
                            >{{ strtoupper($value) }}</button>
                        @endforeach
                    </div>
                </div>

                @php($history = $this->history())

                @if ($history === null)
                    <x-filament::section>
                        <span class="io-muted">Loading history…</span>
                    </x-filament::section>
                @elseif (! $history->isOk())
                    @include('ops::partials.read-state', ['outcome' => $history])
                @else
                    @php($charts = $this->historyCharts($history->data))
                    @php($rangeLabel = strtolower($history->data->range->label()))
                    <div class="io-grid-2" data-node-history="{{ $history->data->range->value }}">
                        @foreach ([
                            ['heading' => 'Running tasks ('.$rangeLabel.')', 'chart' => $charts['tasks'], 'has' => $history->data->hasTaskCounts(), 'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
                            ['heading' => 'CPU % ('.$rangeLabel.')', 'chart' => $charts['cpu'], 'has' => $history->data->hasCpu(), 'y' => ['beginAtZero' => true, 'suggestedMax' => 100]],
                        ] as $index => $panel)
                            <x-filament::section :heading="$panel['heading']">
                                @if ($panel['has'])
                                    @php($chartOptions = [
                                        'maintainAspectRatio' => false,
                                        'interaction' => ['mode' => 'index', 'intersect' => false],
                                        'plugins' => ['legend' => ['display' => true]],
                                        'scales' => ['y' => $panel['y']],
                                    ])
                                    <div wire:key="ops-history-{{ $index }}-{{ md5(json_encode($panel['chart'])) }}" style="height: 14rem;">
                                        <div
                                            x-load
                                            x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
                                            wire:ignore
                                            x-data="chart({ cachedData: @js($panel['chart']), options: @js($chartOptions), type: 'line' })"
                                            class="fi-wi-chart-canvas-ctn"
                                            style="height: 100%;"
                                        >
                                            <canvas x-ref="canvas" role="img" aria-label="{{ $panel['heading'] }}" style="width: 100%; height: 100%;"></canvas>
                                            <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
                                            <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
                                            <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
                                            <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
                                        </div>
                                    </div>
                                @elseif ($index === 0)
                                    <div class="io-row">
                                        <x-filament::badge color="gray">Container Insights off</x-filament::badge>
                                        <span class="io-muted">No ECS/ContainerInsights RunningTaskCount for the cluster in this range: Container Insights is off for the cluster (setting containerInsights) or has no data yet.</span>
                                    </div>
                                @else
                                    <span class="io-muted">No AWS/ECS CPUUtilization for these services in this range.</span>
                                @endif
                            </x-filament::section>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-filament::section>

        @php($outcome = $this->inventory())

        @if ($outcome !== null && ! $outcome->isOk())
            @include('ops::partials.read-state', ['outcome' => $outcome])
        @elseif ($outcome !== null)
            @php($scaling = $this->scaling())
            @if ($scaling !== null && ! $scaling->isOk())
                @include('ops::partials.read-state', ['outcome' => $scaling])
            @endif

            @foreach ($outcome->data as $service)
                <x-filament::section collapsible collapsed persist-collapsed :collapse-id="'ops-nodes-service-'.$service->key">
                    <x-slot name="heading">
                        <span class="io-row" data-node-service="{{ $service->key }}">
                            {{ $service->label }}
                            <span class="io-mono io-muted">{{ $service->name }}</span>
                            @if ($service->isMissing())
                                <x-filament::badge color="danger">missing</x-filament::badge>
                            @else
                                <x-filament::badge :color="$service->running >= $service->desired && $service->desired > 0 ? 'success' : 'warning'">
                                    {{ $service->running }}/{{ $service->desired }} running
                                </x-filament::badge>
                                @if ($service->pending > 0)
                                    <x-filament::badge color="warning">{{ $service->pending }} pending</x-filament::badge>
                                @endif
                                @if ($primary = $service->primaryDeployment())
                                    <x-filament::badge color="gray">{{ $primary->revision }}</x-filament::badge>
                                    @if ($primary->rolloutState)
                                        <x-filament::badge :color="$primary->rolloutState === 'COMPLETED' ? 'success' : ($primary->rolloutState === 'FAILED' ? 'danger' : 'warning')">
                                            {{ strtolower($primary->rolloutState) }}
                                        </x-filament::badge>
                                    @endif
                                @endif
                            @endif
                            @if ($this->isSelf($service->key))
                                <x-filament::badge color="info">this console</x-filament::badge>
                            @endif
                        </span>
                    </x-slot>

                    @if ($this->actionsOffered() && ! $service->isMissing())
                        <x-slot name="afterHeader">
                            {{ ($this->restartServiceAction)(['service' => $service->key]) }}
                        </x-slot>
                    @endif

                    @unless ($service->isMissing())
                        <div class="io-scroll">
                            <table class="io-table">
                                <thead>
                                    <tr>
                                        <th>Task</th><th>Status</th><th>Health</th><th>Revision</th><th>Image digest</th><th>AZ / IP</th><th>Started</th>@if ($this->actionsOffered())<th></th>@endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($service->tasks as $task)
                                        <tr>
                                            <td class="io-mono">{{ $task->id }}</td>
                                            <td>{{ $task->lastStatus }}@if ($task->desiredStatus !== $task->lastStatus) <span class="io-muted">→ {{ $task->desiredStatus }}</span>@endif</td>
                                            <td>
                                                <x-filament::badge :color="$task->isHealthy() ? 'success' : ($task->healthStatus === 'UNHEALTHY' ? 'danger' : 'gray')">
                                                    {{ strtolower($task->healthStatus) }}
                                                </x-filament::badge>
                                            </td>
                                            <td class="io-mono">{{ $task->revision }}</td>
                                            <td class="io-mono" title="{{ $task->image }}">{{ $task->imageDigest ?? '—' }}</td>
                                            <td class="io-mono">{{ $task->availabilityZone }}<br>{{ $task->privateIp }}</td>
                                            <td title="{{ $task->startedAt?->toIso8601String() }}">{{ $task->startedAt?->diffForHumans() ?? '—' }}</td>
                                            @if ($this->actionsOffered())
                                                <td>
                                                    @if ($task->desiredStatus === 'RUNNING')
                                                        {{ ($this->stopTaskAction)(['service' => $service->key, 'task' => $task->id]) }}
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                    @empty
                                        <tr><td colspan="{{ $this->actionsOffered() ? 8 : 7 }}" class="io-muted">No running tasks.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @if ($scaling !== null && $scaling->isOk() && ($target = $scaling->data[$service->key] ?? null))
                            <h4 style="margin-top: 1rem; font-weight: 600;">Autoscaling</h4>
                            <div class="io-row" style="margin: .25rem 0 .5rem;">
                                <span>Min <strong>{{ $target->min }}</strong></span>
                                <span>Max <strong>{{ $target->max }}</strong></span>
                                <span>Desired now <strong>{{ $service->desired }}</strong></span>
                                @if ($this->actionsOffered())
                                    {{ ($this->editCapacityAction)(['service' => $service->key, 'min' => $target->min, 'max' => $target->max]) }}
                                    {{ ($this->setDesiredAction)(['service' => $service->key, 'min' => $target->min, 'max' => $target->max, 'desired' => $service->desired]) }}
                                @endif
                            </div>
                            @if ($target->policies !== [])
                                <div class="io-scroll">
                                    <table class="io-table">
                                        <thead><tr><th>Policy</th><th>Metric</th><th>Target</th><th>Scale-out cooldown</th><th>Scale-in cooldown</th>@if ($this->actionsOffered())<th></th>@endif</tr></thead>
                                        <tbody>
                                            @foreach ($target->policies as $policy)
                                                <tr>
                                                    <td class="io-mono">{{ $policy->name }}</td>
                                                    <td class="io-mono">{{ $policy->metricType() ?? $policy->type }}</td>
                                                    <td>{{ $policy->targetValue() ?? '—' }}</td>
                                                    <td>{{ $policy->scaleOutCooldown() !== null ? $policy->scaleOutCooldown().' s' : '—' }}</td>
                                                    <td>{{ $policy->scaleInCooldown() !== null ? $policy->scaleInCooldown().' s' : '—' }}@if ($policy->disablesScaleIn()) <span class="io-muted">(scale-in off)</span>@endif</td>
                                                    @if ($this->actionsOffered())
                                                        <td>
                                                            @if ($policy->isTargetTracking())
                                                                {{ ($this->editPolicyTargetAction)(['service' => $service->key, 'policy' => $policy->name, 'target' => $policy->targetValue()]) }}
                                                            @endif
                                                        </td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                            <p class="io-muted" style="margin-top: .25rem;">{{ \LaravelAwsOps\Filament\Pages\Nodes::ScalingNote }}</p>
                        @endif

                        @if (count($service->deployments) > 1)
                            <h4 style="margin-top: 1rem; font-weight: 600;">Deployments</h4>
                            <table class="io-table">
                                <thead><tr><th>Status</th><th>Revision</th><th>Rollout</th><th>Running/desired</th><th>Failed tasks</th><th>Updated</th></tr></thead>
                                <tbody>
                                    @foreach ($service->deployments as $deployment)
                                        <tr>
                                            <td>{{ $deployment->status }}</td>
                                            <td class="io-mono">{{ $deployment->revision }}</td>
                                            <td>{{ $deployment->rolloutState ?? '—' }}</td>
                                            <td>{{ $deployment->running }}/{{ $deployment->desired }}</td>
                                            <td>{{ $deployment->failedTasks }}</td>
                                            <td>{{ $deployment->updatedAt?->diffForHumans() ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endif

                        <h4 style="margin-top: 1rem; font-weight: 600;">Recent events <span class="io-muted" style="font-weight: 400;">(last {{ \LaravelAwsOps\Ecs\EcsInventory::EventLimit }})</span></h4>
                        @if ($service->events === [])
                            <p class="io-muted">No events.</p>
                        @else
                            <div class="io-scroll" style="max-height: 18rem; overflow-y: auto;">
                                <table class="io-table">
                                    <tbody>
                                        @foreach ($service->events as $event)
                                            <tr>
                                                <td class="io-mono" style="white-space: nowrap; word-break: normal;" title="{{ $event['at']?->diffForHumans() }}">{{ $event['at']?->utc()->format('Y-m-d H:i:s') ?? '—' }}</td>
                                                <td>{{ $event['message'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    @endunless
                </x-filament::section>
            @endforeach
        @endif
    </div>
    @endif
</x-filament-panels::page>
