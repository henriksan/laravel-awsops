<x-filament-panels::page>
    @include('ops::partials.styles')

    @php($notConfigured = $this->notConfigured())

    @if ($notConfigured !== null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured])
    @else
    <div wire:init="load" wire:poll.60s class="io-stack">
        @php($outcome = $this->alarms())

        @if ($outcome === null)
            <x-filament::section>
                <span class="io-muted">Loading alarms…</span>
            </x-filament::section>
        @elseif (! $outcome->isOk())
            @include('ops::partials.read-state', ['outcome' => $outcome])
        @elseif ($outcome->data === [])
            <x-filament::section>
                <span class="io-muted">No CloudWatch alarms named
                    @foreach ($this->prefixes() as $prefix)
                        <span class="io-mono">{{ $prefix }}*</span>@if (! $loop->last), @endif
                    @endforeach
                </span>
            </x-filament::section>
        @else
            @foreach ($this->grouped($outcome->data) as $state => $alarms)
                @php($alarmState = \LaravelAwsOps\Alarms\AlarmState::from($state))
                <x-filament::section>
                    <x-slot name="heading">
                        <span class="io-row">
                            <x-filament::badge :color="$alarmState->color()">{{ $alarmState->label() }}</x-filament::badge>
                            <span class="io-muted">{{ count($alarms) }}</span>
                        </span>
                    </x-slot>

                    <div class="io-scroll">
                        <table class="io-table">
                            <thead>
                                <tr><th>Alarm</th><th>Condition</th><th>Reason</th><th>Since</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($alarms as $alarm)
                                    <tr>
                                        <td>
                                            <a href="{{ $this->consoleUrl($alarm->name) }}" target="_blank" rel="noopener noreferrer" class="io-mono" style="text-decoration: underline;">{{ $alarm->name }}</a>
                                            @if ($alarm->description)
                                                <div class="io-muted">{{ $alarm->description }}</div>
                                            @endif
                                        </td>
                                        <td class="io-mono">{{ $alarm->condition() }}</td>
                                        <td>{{ $alarm->reason ?? '—' }}</td>
                                        <td style="white-space: nowrap;" title="{{ $alarm->updatedAt?->utc()->format('Y-m-d H:i:s') }} UTC">{{ $alarm->updatedAt?->diffForHumans() ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-filament::section>
            @endforeach
        @endif

        @php($history = $this->history())

        @if ($history !== null)
            <x-filament::section heading="State changes (last {{ \LaravelAwsOps\Alarms\CloudWatchAlarms::HistoryHours }} h)">
                @if (! $history->isOk())
                    @include('ops::partials.read-state', ['outcome' => $history])
                @elseif ($history->data === [])
                    <p class="io-muted">No state changes.</p>
                @else
                    <div class="io-scroll" style="max-height: 24rem; overflow-y: auto;">
                        <table class="io-table">
                            <thead>
                                <tr><th>Time (UTC)</th><th>Alarm</th><th>Change</th><th>Summary</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($history->data as $item)
                                    <tr>
                                        <td class="io-mono" style="white-space: nowrap; word-break: normal;" title="{{ $item->at?->diffForHumans() }}">{{ $item->at?->utc()->format('Y-m-d H:i:s') ?? '—' }}</td>
                                        <td class="io-mono">{{ $item->alarmName }}</td>
                                        <td>
                                            <span class="io-row">
                                                @if ($item->from)
                                                    <x-filament::badge :color="$item->from->color()">{{ $item->from->value }}</x-filament::badge>
                                                @endif
                                                →
                                                @if ($item->to)
                                                    <x-filament::badge :color="$item->to->color()">{{ $item->to->value }}</x-filament::badge>
                                                @endif
                                            </span>
                                        </td>
                                        <td>{{ $item->summary }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
    @endif
</x-filament-panels::page>
