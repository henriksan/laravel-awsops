<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div class="io-stack" data-ops-app-state="apm">
        <a class="io-link io-muted" href="{{ $this->backUrl() }}">← All routes</a>

        @php($timeline = $this->timeline())

        @if (! $timeline->isOk())
            @include('ops::partials.read-state', ['outcome' => $timeline])
        @elseif ($timeline->data === null)
            <x-filament::section>
                <p class="io-muted">NightOwl has no request with this trace for {{ $this->scope()->environment }} (single requests are kept 14 days).</p>
            </x-filament::section>
        @else
            @php($request = $timeline->data['request'])
            @php($events = $timeline->data['events'])

            <x-filament::section>
                <x-slot name="heading">
                    <span class="io-row">
                        <span class="io-mono">{{ $request['method'] }} {{ $request['url'] }}</span>
                        <x-filament::badge :color="$request['status'] >= 500 ? 'danger' : ($request['status'] >= 400 ? 'warning' : 'success')">{{ $request['status'] }}</x-filament::badge>
                    </span>
                </x-slot>
                <div class="io-tiles">
                    @include('ops::partials.apm-tile', ['label' => 'Duration', 'value' => $request['duration_ms'] === null ? '—' : number_format($request['duration_ms'], 1).' ms'])
                    @include('ops::partials.apm-tile', ['label' => 'Route', 'value' => $request['route']])
                    @include('ops::partials.apm-tile', ['label' => 'Node', 'value' => $request['server'] ?? '—'])
                    @include('ops::partials.apm-tile', ['label' => 'Peak memory', 'value' => $request['memory_mb'] === null ? '—' : $request['memory_mb'].' MB'])
                    @include('ops::partials.apm-tile', ['label' => 'At (UTC)', 'value' => substr($request['at'], 0, 19)])
                </div>
                <table class="io-table" style="margin-top: 1rem;">
                    <thead><tr>@foreach ($request['phases'] as $phase => $ms)<th class="io-num">{{ $phase }}</th>@endforeach</tr></thead>
                    <tbody><tr>@foreach ($request['phases'] as $ms)<td class="io-num">{{ $ms === null ? '—' : number_format($ms, 1).' ms' }}</td>@endforeach</tr></tbody>
                </table>
            </x-filament::section>

            <x-filament::section heading="Timeline">
                @if ($events === [])
                    <p class="io-muted">This request recorded no queries, cache events, outgoing requests, log lines or exceptions.</p>
                @else
                    @if ($timeline->data['truncated'])
                        <p class="io-muted">Cut at {{ \LaravelAwsOps\Apm\RequestsRead::EVENTS }} events of a kind.</p>
                    @endif
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead><tr><th class="io-num">+ms</th><th>Type</th><th>Event</th><th>Where</th><th class="io-num">Duration</th></tr></thead>
                            <tbody>
                                @foreach ($events as $event)
                                    <tr>
                                        <td class="io-num">{{ number_format($event['offset_ms'], 1) }}</td>
                                        <td>
                                            <x-filament::badge :color="match ($event['type']) { 'exception' => 'danger', 'log' => in_array($event['level'], ['error', 'critical', 'alert', 'emergency'], true) ? 'danger' : 'gray', 'query' => 'info', default => 'gray' }">
                                                {{ $event['type'] === 'log' ? 'log '.$event['level'] : $event['type'] }}
                                            </x-filament::badge>
                                        </td>
                                        <td class="io-mono io-log">{{ $event['label'] }}</td>
                                        <td class="io-mono io-muted">{{ $event['detail'] ?? '' }}</td>
                                        <td class="io-num">{{ $event['duration_ms'] === null ? '' : number_format($event['duration_ms'], 2).' ms' }}</td>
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
