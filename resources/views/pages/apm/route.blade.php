<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div wire:poll.60s class="io-stack" data-ops-app-state="apm">
        <a class="io-link io-muted" href="{{ $this->backUrl() }}">← All routes</a>

        @php($scope = $this->scope())
        @include('ops::partials.apm-scope', ['scope' => $scope])

        @php($detail = $this->detail())

        @if (! $detail->isOk())
            @include('ops::partials.read-state', ['outcome' => $detail])
        @elseif ($detail->data === null)
            <x-filament::section>
                <p class="io-muted">This route has no requests in this range.</p>
            </x-filament::section>
        @else
            @php($data = $detail->data)
            @php($totals = $data['totals'])
            @php($charts = $this->charts($scope, $data))

            <h2 class="io-mono" style="font-size: 1.1rem; font-weight: 600;">{{ $data['route'] }}</h2>

            <div class="io-tiles">
                @include('ops::partials.apm-tile', ['label' => 'Calls', 'value' => number_format($totals['call_count'])])
                @include('ops::partials.apm-tile', ['label' => '4xx', 'value' => number_format($totals['client_error_count'])])
                @include('ops::partials.apm-tile', ['label' => '5xx', 'value' => number_format($totals['server_error_count']), 'warn' => $totals['server_error_count'] > 0])
                @include('ops::partials.apm-tile', ['label' => 'Avg', 'value' => $totals['avg_ms'] === null ? '—' : number_format($totals['avg_ms'], 1).' ms'])
                @include('ops::partials.apm-tile', ['label' => 'p50', 'value' => $totals['p50_ms'] === null ? '—' : number_format($totals['p50_ms'], 1).' ms'])
                @include('ops::partials.apm-tile', ['label' => 'p95', 'value' => $totals['p95_ms'] === null ? '—' : number_format($totals['p95_ms'], 1).' ms'])
                @include('ops::partials.apm-tile', ['label' => 'p99', 'value' => $totals['p99_ms'] === null ? '—' : number_format($totals['p99_ms'], 1).' ms'])
            </div>

            <div class="io-grid-2">
                @include('ops::partials.apm-chart', ['heading' => 'Requests', 'type' => 'bar', 'chart' => $charts['requests'], 'options' => ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]]])
                @include('ops::partials.apm-chart', ['heading' => 'Duration (p95)', 'chart' => $charts['duration']])
            </div>

            <x-filament::section heading="Recent requests">
                @if ($data['recent'] === [])
                    <p class="io-muted">No single requests kept for this range (NightOwl keeps them 14 days; the agent samples).</p>
                @else
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead><tr><th>At (UTC)</th><th>Method</th><th>URL</th><th class="io-num">Status</th><th class="io-num">Duration</th><th class="io-num">Queries</th><th>Node</th></tr></thead>
                            <tbody>
                                @foreach ($data['recent'] as $request)
                                    <tr>
                                        <td class="io-mono">
                                            @if ($request['trace'])
                                                <a class="io-link" href="{{ $this->timelineUrl($request['trace']) }}">{{ substr($request['at'], 0, 19) }}</a>
                                            @else
                                                {{ substr($request['at'], 0, 19) }}
                                            @endif
                                        </td>
                                        <td>{{ $request['method'] }}</td>
                                        <td class="io-mono io-clip" title="{{ $request['url'] }}">{{ $request['url'] }}</td>
                                        <td class="io-num" @style(['color: #dc2626' => $request['status'] >= 500])>{{ $request['status'] }}</td>
                                        <td class="io-num">{{ $request['duration_ms'] === null ? '—' : number_format($request['duration_ms'], 1).' ms' }}</td>
                                        <td class="io-num">{{ $request['queries'] }}</td>
                                        <td class="io-mono io-muted">{{ $request['server'] ?? '—' }}</td>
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
