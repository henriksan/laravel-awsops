<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div wire:poll.60s class="io-stack" data-ops-app-state="apm">
        @php
            $scope = $this->scope();
            $overview = $this->overview();
        @endphp
        @include('ops::partials.apm-scope', ['scope' => $scope])

        @if (! $overview->isOk())
            @include('ops::partials.read-state', ['outcome' => $overview])
        @else
            @php
                $data = $overview->data;
                $totals = $data['totals'];
                $charts = $this->charts($scope, $data);
                $ms = fn (?float $value): string => $value === null ? '—' : number_format($value, 1).' ms';
                $linkScope = $this->linkScope();
                $successes = $totals['requests'] - $totals['client_errors'] - $totals['server_errors'];
                $chartOptions = \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::cardChartOptions();
                $stackedOptions = array_replace_recursive($chartOptions, ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]]);
            @endphp

            <x-ops::panel title="Activity" icon="heroicon-o-globe-alt" :link="['label' => 'Requests', 'url' => \LaravelAwsOps\Filament\Pages\Apm\Requests::getUrl($linkScope, panel: \LaravelAwsOps\Filament\ConsolePanelProvider::PanelId)]">
                <div class="io-cards">
                    <x-ops::card label="Requests" :value="number_format($totals['requests'])" :from="$scope->from" :to="$scope->to" :legend="[
                        ['label' => '1/2/3xx', 'value' => number_format($successes), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::OK],
                        ['label' => '4xx', 'value' => number_format($totals['client_errors']), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::WARN],
                        ['label' => '5xx', 'value' => number_format($totals['server_errors']), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::BAD, 'warn' => $totals['server_errors'] > 0],
                    ]">
                        @include('ops::partials.apm-canvas', ['label' => 'Requests', 'type' => 'bar', 'chart' => $charts['requests'], 'options' => $stackedOptions, 'height' => '12rem'])
                    </x-ops::card>

                    <x-ops::card label="Duration" :value="$ms($totals['avg_ms'] ?? null)" :from="$scope->from" :to="$scope->to" :legend="[
                        ['label' => 'Avg', 'value' => $ms($totals['avg_ms'] ?? null), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::LINE],
                        ['label' => 'p95', 'value' => $ms($totals['p95_ms']), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::WARN],
                    ]">
                        @include('ops::partials.apm-canvas', ['label' => 'Request duration', 'chart' => $charts['duration'], 'options' => $chartOptions, 'height' => '12rem'])
                    </x-ops::card>
                </div>
            </x-ops::panel>

            <x-ops::panel title="Application" icon="heroicon-o-window" :link="['label' => 'Issues', 'url' => \LaravelAwsOps\Filament\Pages\Apm\Issues::getUrl($linkScope, panel: \LaravelAwsOps\Filament\ConsolePanelProvider::PanelId)]">
                <div class="io-cards">
                    <x-ops::card label="Exceptions" :value="number_format($totals['exceptions'])" :warn="$totals['exceptions'] > 0" :from="$scope->from" :to="$scope->to">
                        @if ($totals['exceptions'] === 0)
                            <div class="io-empty">No exceptions reported in the {{ strtolower($scope->range->label()) }}.</div>
                        @else
                            @include('ops::partials.apm-canvas', ['label' => 'Exceptions', 'type' => 'bar', 'chart' => $charts['exceptions'], 'options' => $chartOptions, 'height' => '12rem'])
                        @endif
                    </x-ops::card>

                    <x-ops::card label="Jobs" :value="number_format($totals['jobs_processed'] + $totals['jobs_failed'] + ($totals['jobs_released'] ?? 0))" :from="$scope->from" :to="$scope->to" :legend="[
                        ['label' => 'Failed', 'value' => number_format($totals['jobs_failed']), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::BAD, 'warn' => $totals['jobs_failed'] > 0],
                        ['label' => 'Processed', 'value' => number_format($totals['jobs_processed']), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::OK],
                        ['label' => 'Released', 'value' => number_format($totals['jobs_released'] ?? 0), 'color' => \LaravelAwsOps\Filament\Pages\Apm\ApplicationOverview::WARN],
                    ]">
                        @include('ops::partials.apm-canvas', ['label' => 'Jobs', 'type' => 'bar', 'chart' => $charts['jobs'], 'options' => $stackedOptions, 'height' => '12rem'])
                    </x-ops::card>
                </div>
            </x-ops::panel>

            <x-ops::panel title="Performance" icon="heroicon-o-bolt" :link="['label' => 'Queries', 'url' => \LaravelAwsOps\Filament\Pages\Apm\Queries::getUrl($linkScope, panel: \LaravelAwsOps\Filament\ConsolePanelProvider::PanelId)]">
                <div class="io-cards">
                    <div class="io-card">
                        <div class="io-label">Slowest routes (p95)</div>
                        <div class="io-card-body">
                            @if ($data['slowest_routes'] === [])
                                <p class="io-muted">No requests in this range.</p>
                            @else
                                <div class="io-scroll"><table class="io-table">
                                    <thead><tr><th>Route</th><th class="io-num">Calls</th><th class="io-num">p95</th></tr></thead>
                                    <tbody>
                                        @foreach ($data['slowest_routes'] as $route)
                                            <tr>
                                                <td class="io-mono">{{ $route['route'] }}</td>
                                                <td class="io-num">{{ number_format($route['calls']) }}</td>
                                                <td class="io-num">{{ $ms($route['p95_ms']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            @endif
                        </div>
                    </div>
                    <div class="io-card">
                        <div class="io-label">Costliest queries (total time)</div>
                        <div class="io-card-body">
                            @if ($data['slowest_queries'] === [])
                                <p class="io-muted">No queries in this range.</p>
                            @else
                                <div class="io-scroll"><table class="io-table">
                                    <thead><tr><th>Query</th><th class="io-num">Calls</th><th class="io-num">Total</th><th class="io-num">p95</th></tr></thead>
                                    <tbody>
                                        @foreach ($data['slowest_queries'] as $query)
                                            <tr>
                                                <td class="io-mono io-clip" title="{{ $query['sql'] }}">{{ $query['sql'] }}</td>
                                                <td class="io-num">{{ number_format($query['calls']) }}</td>
                                                <td class="io-num">{{ number_format($query['total_ms'] ?? 0, 0) }} ms</td>
                                                <td class="io-num">{{ $ms($query['p95_ms']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            @endif
                        </div>
                    </div>
                </div>
            </x-ops::panel>

            <x-ops::panel title="Nodes" icon="heroicon-o-server" :link="['label' => 'Nodes', 'url' => \LaravelAwsOps\Filament\Pages\Nodes::getUrl(panel: \LaravelAwsOps\Filament\ConsolePanelProvider::PanelId)]">
                <div class="io-card">
                    @if ($data['nodes'] === [])
                        <p class="io-muted">No single requests or exceptions from any node in this range.</p>
                    @else
                        <div class="io-scroll"><table class="io-table">
                            <thead><tr><th>Node</th><th class="io-num">Requests</th><th class="io-num">5xx</th><th class="io-num">Avg</th><th class="io-num">p95</th><th class="io-num">Exceptions</th></tr></thead>
                            <tbody>
                                @foreach ($data['nodes'] as $node)
                                    <tr>
                                        <td class="io-mono">{{ $node['server'] }}</td>
                                        <td class="io-num">{{ number_format($node['requests']) }}</td>
                                        <td class="io-num" @style(['color: #e11d48' => $node['server_errors'] > 0])>{{ number_format($node['server_errors']) }}</td>
                                        <td class="io-num">{{ $ms($node['avg_ms']) }}</td>
                                        <td class="io-num">{{ $ms($node['p95_ms']) }}</td>
                                        <td class="io-num">{{ number_format($node['exceptions']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table></div>
                        <p class="io-muted" style="margin-top: .5rem;">From the single requests NightOwl keeps (14 days); node names are the tasks' host names.</p>
                    @endif
                </div>
            </x-ops::panel>
        @endif
    </div>
</x-filament-panels::page>
