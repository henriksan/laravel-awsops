<x-filament-panels::page>
    @include('ops::partials.styles')
    <style>
        .io-mode-table td.io-mode-current, .io-mode-table th.io-mode-current { background: rgba(37, 99, 235, .10); }
        .io-mode-table tr.io-mode-differs td { font-weight: 600; }
        .io-mode-table tr.io-mode-differs td:first-child { box-shadow: inset 3px 0 0 #f59e0b; }
        .io-mode-table tr.io-mode-same td { opacity: .7; }
    </style>

    @php($unavailable = $this->unavailableReason())

    <div @if ($unavailable === null && $this->shouldPoll()) wire:poll.15s @endif class="io-stack">
        @if (! $this->isConfigured())
            <x-filament::section>
                <div class="io-row" data-infra-mode-not-configured>
                    <x-filament::badge color="gray">Not configured</x-filament::badge>
                    <span>{{ $unavailable }}</span>
                </div>
            </x-filament::section>
        @elseif (! $this->hasToken())
            <x-filament::section>
                <div class="io-row" data-infra-mode-no-token>
                    <x-filament::badge color="warning">No GitHub token</x-filament::badge>
                    <span>
                        This page reads {{ $this->repo() }} and starts its workflow {{ $this->workflow() }} with a fine-grained GitHub token
                        (Actions read/write, Contents read on that repository). Store it under the settings key <span class="io-mono">{{ $this->tokenKey() }}</span>
                        through the host's settings, or with <span class="io-mono">app(LaravelAwsOps\Contracts\SettingsStore::class)->set('{{ $this->tokenKey() }}', …)</span>.
                    </span>
                </div>
            </x-filament::section>
        @elseif ($unavailable !== null)
            <x-filament::section>
                <div class="io-row" data-infra-mode-unavailable>
                    <x-filament::badge color="danger">Unavailable</x-filament::badge>
                    <span>{{ $unavailable }}</span>
                </div>
            </x-filament::section>
        @else
            @php($current = $this->current())
            @php($modes = $this->modes())
            @php($definitions = $this->definitions())
            @php($currentName = $this->currentModeName())

            {{-- Current mode --}}
            <x-filament::section>
                <x-slot name="heading">Current mode</x-slot>
                @if (! $current->isOk())
                    <div class="io-row">
                        <x-filament::badge color="warning">Unavailable</x-filament::badge>
                        <span>{{ $current->message }}</span>
                    </div>
                @elseif ($currentName === null)
                    <span class="io-muted">No infra_mode in {{ $this->modePath() }} on {{ $this->ref() }}: Terraform uses its default mode.</span>
                @else
                    <div class="io-row">
                        <x-filament::badge color="primary" size="lg">{{ $definitions?->label($currentName) ?? $currentName }}</x-filament::badge>
                        <span class="io-mono io-muted">{{ $currentName }}</span>
                        @if ($definitions?->modes[$currentName]['description'] ?? null)
                            <span>{{ $definitions->modes[$currentName]['description'] }}</span>
                        @endif
                    </div>
                    @if ($current->data->hasOverrides())
                        <div style="margin-top: .75rem;">
                            <p><strong>Overrides</strong> <span class="io-muted">(set in {{ $this->modePath() }}; they win over the mode)</span></p>
                            <ul class="io-mono" style="margin-top: .25rem;">
                                @foreach ($current->data->overrides as $variable => $value)
                                    <li>{{ $variable }} = {{ $value }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @endif
                @if ($expiry = $this->tokenExpiry())
                    <p class="io-muted" style="margin-top: .75rem;">GitHub token expires {{ $expiry }}.</p>
                @endif
            </x-filament::section>

            @if ($this->canOperate())
                <x-filament::section>
                    <x-slot name="heading">Switching</x-slot>
                    @if ($this->actionsUnlocked())
                        <div class="io-row">
                            <x-filament::badge color="warning">Unlocked</x-filament::badge>
                            <span>Switching works for five minutes from your step-up. It asks for confirmation and is audited.</span>
                        </div>
                    @else
                        @include('ops::partials.step-up', ['message' => 'Switching the infra mode needs a step-up:', 'passkeyOffered' => $this->stepUpPasskeyOffered()])
                    @endif
                </x-filament::section>
            @endif

            {{-- The modes side by side --}}
            <x-filament::section>
                <x-slot name="heading">Modes</x-slot>
                <x-slot name="description">From {{ $this->modesPath() }} on {{ $this->ref() }}. Rows where the modes differ are marked; the current mode's column is highlighted.</x-slot>

                @if (! $modes->isOk())
                    <div class="io-row">
                        <x-filament::badge color="warning">Unavailable</x-filament::badge>
                        <span>{{ $modes->message }}</span>
                    </div>
                @elseif ($definitions === null)
                    <div class="io-row">
                        <x-filament::badge color="gray">Not available yet</x-filament::badge>
                        <span>Mode definitions not available yet: {{ $this->modesPath() }} is not on {{ $this->ref() }}.</span>
                    </div>
                @else
                    <div class="io-scroll">
                        <table class="io-table io-mode-table">
                            <thead>
                                <tr>
                                    <th>Attribute</th>
                                    @foreach ($definitions->modes as $name => $mode)
                                        <th @class(['io-mode-current' => $name === $currentName])>
                                            {{ $mode['label'] }}
                                            @if ($name === $currentName)
                                                <x-filament::badge color="primary" size="sm">current</x-filament::badge>
                                            @endif
                                            @if ($mode['description'])
                                                <div class="io-muted" style="font-weight: 400; white-space: normal; max-width: 18rem;">{{ $mode['description'] }}</div>
                                            @endif
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($definitions->rows() as $row)
                                    <tr @class(['io-mode-differs' => $row['differs'], 'io-mode-same' => ! $row['differs']]) data-attribute="{{ $row['key'] }}" data-differs="{{ $row['differs'] ? 'yes' : 'no' }}">
                                        <td title="{{ $row['key'] }}">{{ $row['label'] }}</td>
                                        @foreach ($row['values'] as $name => $value)
                                            <td @class(['io-mono', 'io-mode-current' => $name === $currentName])>{{ $value }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                @if ($this->canOperate())
                                    <tr>
                                        <td></td>
                                        @foreach ($definitions->modes as $name => $mode)
                                            <td @class(['io-mode-current' => $name === $currentName])>{{ ($this->switchModeAction)(['mode' => $name]) }}</td>
                                        @endforeach
                                    </tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>

            {{-- The workflow's latest runs --}}
            @php($runs = $this->runs())
            <x-filament::section>
                <x-slot name="heading">Workflow runs</x-slot>
                <x-slot name="description">
                    The latest runs of <a href="{{ $this->workflowUrl() }}" target="_blank" rel="noopener noreferrer" class="underline">{{ $this->workflow() }}</a>@if ($this->shouldPoll()), refreshed every 15 s while one is running @endif.
                </x-slot>

                @if (! $runs->isOk())
                    <div class="io-row">
                        <x-filament::badge color="warning">Unavailable</x-filament::badge>
                        <span>{{ $runs->message }}</span>
                    </div>
                @elseif ($runs->data === [])
                    <span class="io-muted">No runs yet.</span>
                @else
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead>
                                <tr><th>Run</th><th>State</th><th>Trigger</th><th>Started</th><th></th></tr>
                            </thead>
                            <tbody>
                                @foreach ($runs->data as $run)
                                    <tr>
                                        <td>{{ $run->title }}</td>
                                        <td><x-filament::badge :color="$run->color()">{{ $run->stateLabel() }}</x-filament::badge></td>
                                        <td>{{ $run->event }}@if ($run->actor) <span class="io-muted">by {{ $run->actor }}</span>@endif</td>
                                        <td title="{{ $run->startedAt?->toIso8601String() }}">{{ $run->startedAt?->diffForHumans() ?? '—' }}</td>
                                        <td>
                                            @if ($run->url && str_starts_with($run->url, 'https://'))
                                                <a href="{{ $run->url }}" target="_blank" rel="noopener noreferrer" class="underline">Open on GitHub</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>

</x-filament-panels::page>
