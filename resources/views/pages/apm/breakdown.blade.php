<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div wire:poll.60s class="io-stack" data-ops-app-state="apm">
        @php($scope = $this->scope())
        @php($breakdown = $this->breakdown())
        @include('ops::partials.apm-scope', ['scope' => $scope])

        @php($outcome = $this->data())

        @if (! $outcome->isOk())
            @include('ops::partials.read-state', ['outcome' => $outcome])
        @else
            @php($data = $outcome->data)
            @php($totals = $data['totals'])

            <div class="io-tiles">
                @foreach ($breakdown->sums as $column => $heading)
                    @include('ops::partials.apm-tile', ['label' => $heading, 'value' => number_format($totals[$column]), 'warn' => in_array($column, $breakdown->warn, true) && $totals[$column] > 0])
                @endforeach
                @if ($breakdown->durations)
                    @include('ops::partials.apm-tile', ['label' => 'Avg', 'value' => ($totals['avg_ms'] ?? null) === null ? '—' : number_format($totals['avg_ms'], 1).' ms'])
                    @include('ops::partials.apm-tile', ['label' => 'p95', 'value' => ($totals['p95_ms'] ?? null) === null ? '—' : number_format($totals['p95_ms'], 1).' ms'])
                @endif
            </div>

            @include('ops::partials.apm-chart', ['heading' => $breakdown->heading, 'type' => 'bar', 'chart' => $this->chart($scope, $data), 'options' => ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]]])

            <x-filament::section :heading="$breakdown->heading">
                @if ($data['rows'] === [])
                    <p class="io-muted">Nothing recorded in this range.</p>
                @else
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    @foreach ($breakdown->sums as $heading)
                                        <th class="io-num">{{ $heading }}</th>
                                    @endforeach
                                    @if ($breakdown->durations)
                                        <th class="io-num">Avg</th>
                                        <th class="io-num">p95</th>
                                        <th class="io-num">Total time</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($data['rows'] as $row)
                                    <tr>
                                        <td>
                                            <div class="io-mono io-clip" title="{{ $row['name'] }}">{{ $row['name'] }}</div>
                                            @if ($row['detail'])
                                                <div class="io-muted io-mono">{{ $row['detail'] }}</div>
                                            @endif
                                        </td>
                                        @foreach (array_keys($breakdown->sums) as $column)
                                            <td class="io-num" @style(['color: #dc2626' => in_array($column, $breakdown->warn, true) && $row['sums'][$column] > 0])>{{ number_format($row['sums'][$column]) }}</td>
                                        @endforeach
                                        @if ($breakdown->durations)
                                            <td class="io-num">{{ $row['avg_ms'] === null ? '—' : number_format($row['avg_ms'], 1).' ms' }}</td>
                                            <td class="io-num">{{ $row['p95_ms'] === null ? '—' : number_format($row['p95_ms'], 1).' ms' }}</td>
                                            <td class="io-num">{{ number_format(($row['total_ms'] ?? 0) / 1000, 1) }} s</td>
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
</x-filament-panels::page>
