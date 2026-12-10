<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div wire:poll.60s class="io-stack" data-ops-app-state="apm">
        @php($scope = $this->scope())
        @include('ops::partials.apm-scope', ['scope' => $scope])

        @php($routes = $this->routeRows())

        @if (! $routes->isOk())
            @include('ops::partials.read-state', ['outcome' => $routes])
        @else
            <x-filament::section heading="Routes">
                @if ($routes->data === [])
                    <p class="io-muted">No requests in this range.</p>
                @else
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead>
                                <tr>
                                    <th>Route</th>
                                    <th class="io-num">Calls</th>
                                    <th class="io-num">2xx/3xx</th>
                                    <th class="io-num">4xx</th>
                                    <th class="io-num">5xx</th>
                                    <th class="io-num">Avg</th>
                                    <th class="io-num">p95</th>
                                    <th class="io-num">Total time</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($routes->data as $route)
                                    <tr>
                                        <td class="io-mono"><a class="io-link" href="{{ $this->routeUrl($route['hash']) }}">{{ $route['route'] }}</a></td>
                                        <td class="io-num">{{ number_format($route['calls']) }}</td>
                                        <td class="io-num">{{ number_format($route['success']) }}</td>
                                        <td class="io-num">{{ number_format($route['client_errors']) }}</td>
                                        <td class="io-num" @style(['color: #dc2626' => $route['server_errors'] > 0])>{{ number_format($route['server_errors']) }}</td>
                                        <td class="io-num">{{ $route['avg_ms'] === null ? '—' : number_format($route['avg_ms'], 1).' ms' }}</td>
                                        <td class="io-num">{{ $route['p95_ms'] === null ? '—' : number_format($route['p95_ms'], 1).' ms' }}</td>
                                        <td class="io-num">{{ number_format(($route['total_ms'] ?? 0) / 1000, 1) }} s</td>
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
