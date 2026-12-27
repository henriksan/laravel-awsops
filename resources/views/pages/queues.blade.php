<x-filament-panels::page>
    @include('ops::partials.styles')

    <div class="io-stack">
        @php($appQueues = $this->appQueues())
        @php($appName = $this->appName())
        @php($failedJobs = $appQueues->isOk() ? ($appQueues->data['failed']['jobs'] ?? []) : [])
        <div data-ops-app-state="queues">
            @if (! $appQueues->isOk())
                @include('ops::partials.read-state', ['outcome' => $appQueues])
            @else
                @php($queuesData = $appQueues->data)
                <x-filament::section>
                    <x-slot name="heading">Queues on {{ $appName }}</x-slot>
                    <x-slot name="description">Connection <span class="io-mono">{{ $queuesData['connection'] ?? '—' }}</span> · driver <span class="io-mono">{{ $queuesData['driver'] ?? '—' }}</span></x-slot>
                    <div class="io-scroll">
                        <table class="io-table">
                            {{-- An agent before 0.3.1 sends only the total (size). --}}
                            <thead><tr><th>Queue</th><th>Waiting</th><th>Delayed</th><th>Running</th><th>Oldest waiting</th><th>Total</th></tr></thead>
                            <tbody>
                                @foreach ($queuesData['queues'] ?? [] as $queue)
                                    <tr data-ops-queue="{{ $queue['name'] ?? '' }}">
                                        <td class="io-mono">{{ $queue['name'] ?? '—' }}</td>
                                        <td>{{ $queue['waiting'] ?? '—' }}</td>
                                        <td>{{ $queue['delayed'] ?? '—' }}</td>
                                        <td>{{ $queue['running'] ?? '—' }}</td>
                                        <td>{{ isset($queue['oldest_waiting_at']) && is_string($queue['oldest_waiting_at']) ? \Illuminate\Support\Carbon::parse($queue['oldest_waiting_at'])->diffForHumans(short: true) : '—' }}</td>
                                        <td>{{ $queue['size'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p style="margin-top: .75rem;" data-ops-failed-count>Failed jobs: {{ $queuesData['failed']['count'] ?? 0 }}</p>
                    @if ($failedJobs !== [])
                        <div class="io-scroll" style="margin-top: .5rem;">
                            <table class="io-table">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Queue</th>
                                        <th>Job</th>
                                        <th>Exception</th>
                                        <th>Failed at</th>
                                        @if ($this->actionsUnlocked())
                                            <th></th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($failedJobs as $job)
                                        <tr>
                                            <td class="io-mono">{{ $job['id'] ?? '—' }}</td>
                                            <td class="io-mono">{{ $job['queue'] ?? '—' }}</td>
                                            <td class="io-mono">{{ $job['job'] ?? '—' }}</td>
                                            <td class="io-mono">{{ $job['exception'] ?? '—' }}</td>
                                            <td>{{ $job['failed_at'] ?? '—' }}</td>
                                            @if ($this->actionsUnlocked())
                                                <td>
                                                    @if (is_string($job['id'] ?? null) || is_int($job['id'] ?? null))
                                                        <span class="io-row">
                                                            <x-filament::button size="xs" color="gray" wire:click="retryFailedJob(@js((string) $job['id']))">Retry</x-filament::button>
                                                            <x-filament::button size="xs" color="danger" wire:click="forgetFailedJob(@js((string) $job['id']))">Forget</x-filament::button>
                                                        </span>
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>
            @endif
        </div>

        @php($showHorizon = $this->isLocalApp() && $this->horizonInstalled())
        @if ($this->canOperate() && ($showHorizon || $failedJobs !== []))
            <x-filament::section>
                <x-slot name="heading">{{ $showHorizon ? 'Horizon actions' : 'Failed job actions' }}</x-slot>
                @if ($this->actionsUnlocked())
                    <div class="io-row">
                        <x-filament::badge color="warning">Unlocked</x-filament::badge>
                        <span>{{ $showHorizon ? 'Retrying jobs and batches and monitoring tags work' : 'Retrying and forgetting failed jobs works' }} for five minutes from your step-up. Each one is audited.</span>
                    </div>
                @else
                    @include('ops::partials.step-up', ['message' => $showHorizon ? 'Retrying jobs and monitoring tags needs a step-up:' : 'Retrying and forgetting failed jobs needs a step-up:'])
                @endif
            </x-filament::section>
        @endif

        @php($problem = $this->appProblem())
        @if ($problem !== null)
            <x-filament::section>
                <div class="io-row">
                    <x-filament::badge color="warning">Not configured</x-filament::badge>
                    <span>{{ $problem }}</span>
                </div>
            </x-filament::section>
        @else
            @php($depths = $this->depths())
            @if ($depths !== null && ! $depths->isOk())
                @include('ops::partials.read-state', ['outcome' => $depths])
            @elseif ($depths !== null)
                <x-filament::section>
                    <x-slot name="heading">Queue depths (Redis, AWS mapping)</x-slot>
                    <x-slot name="description">{{ $this->appId() }}</x-slot>
                    @if ($depths->data === [])
                        <p class="io-muted">This app has no queues configured (ops.aws.apps.{{ $this->appId() }}.queues).</p>
                    @else
                        <div class="io-scroll">
                            <table class="io-table">
                                <thead>
                                    <tr>
                                        <th>Service</th>
                                        <th>Queue</th>
                                        <th>Waiting</th>
                                        <th>Delayed</th>
                                        <th>Reserved</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($depths->data as $depth)
                                        <tr>
                                            <td>{{ $depth->label }}</td>
                                            <td class="io-mono">{{ $depth->queue }}</td>
                                            <td>{{ $depth->pending }}</td>
                                            <td>{{ $depth->delayed }}</td>
                                            <td>{{ $depth->reserved }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>
            @endif
        @endif

        @if ($showHorizon)
            {{-- The content area's full width; the viewport's height below the top bar and the page heading. --}}
            <iframe src="{{ $this->horizonUrl() }}" title="Laravel Horizon" class="io-horizon" style="display: block; width: 100%; height: calc(100dvh - 10rem); min-height: 28rem; border: 0; border-radius: .75rem;"></iframe>
        @elseif (! $this->isLocalApp())
            <x-filament::section>
                <p class="io-muted">Horizon is embedded for this console's own app only.</p>
            </x-filament::section>
        @else
            <x-filament::section>
                <p class="io-muted">Laravel Horizon is not installed in this app; the queue depths above are read from Redis.</p>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
