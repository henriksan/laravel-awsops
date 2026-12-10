<x-filament-panels::page>
    @include('ops::partials.styles')
    <style>
        .io-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: .75rem; }
        .io-tile { padding: .75rem 1rem; border-radius: .75rem; border: 1px solid rgba(127,127,127,.2); }
        .io-tile-label { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; }
        .io-tile-value { font-size: 1.5rem; font-weight: 600; font-variant-numeric: tabular-nums; }
        .io-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    </style>

    @php($notConfigured = $this->notConfigured())
    @php($snapshot = $notConfigured === null ? $this->snapshot() : null)

    @if ($snapshot === null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured ?? \LaravelAwsOps\Support\ReadOutcome::unavailable('No app is shown.')])
    @else
    @php($report = $snapshot->report)
    @php($usd = fn ($amount, bool $signed = false): string => \LaravelAwsOps\Costs\Usd::format($amount, $signed))

    <div class="io-stack">
        <x-filament::section>
            <div class="io-row" style="justify-content: space-between;">
                <span class="io-muted" data-costs-as-of>
                    {{ $snapshot->today->format('F Y') }} · Cost Explorer data as of {{ $snapshot->dataAsOf()->format('M j, Y, H:i') }} UTC ({{ $snapshot->dataAsOf()->diffForHumans() }})
                </span>
                <x-filament::button size="sm" color="gray" icon="heroicon-o-arrow-path" wire:click="refreshCosts" wire:loading.attr="disabled" wire:target="refreshCosts">Refresh</x-filament::button>
            </div>
            <p class="io-muted" style="margin-top: .5rem;">
                Unblended cost in USD, as the Cost Explorer console shows it by default. Cost Explorer updates its data a few times a day and bills every request (USD 0.01),
                so the page keeps what it read for {{ $this->cacheHours() }} hours; Refresh reads again, at most once every {{ $this->refreshMinutes() }} minutes.
            </p>
        </x-filament::section>

        @if ($report === null)
            @include('ops::partials.read-state', ['outcome' => $snapshot->monthToDate->outcome])
        @else
            <div class="io-tiles">
                @foreach ([
                    ['label' => 'Month to date', 'value' => $usd($report->monthToDate), 'warn' => false],
                    ['label' => $report->estimateIsForecast ? 'Forecast month total' : 'Projected month total', 'value' => $usd($report->estimatedMonth), 'warn' => false],
                    ['label' => 'Last month', 'value' => $usd($report->lastMonth), 'warn' => false],
                    ['label' => 'Forecast vs last month', 'value' => $usd($report->changeFromLastMonth(), signed: true), 'warn' => $report->changeFromLastMonth()?->isPositive() ?? false],
                ] as $tile)
                    <div class="io-tile">
                        <div class="io-tile-label io-muted">{{ $tile['label'] }}</div>
                        <div class="io-tile-value" @style(['color: #dc2626' => $tile['warn']])>{{ $tile['value'] }}</div>
                    </div>
                @endforeach
            </div>

            <x-filament::section>
                <p data-costs-estimate-basis>
                    @if ($report->estimateIsForecast)
                        Forecast month total: month to date plus the Cost Explorer forecast of {{ $usd($report->forecastRemainder) }} from today to the end of the month.
                    @else
                        <x-filament::badge color="warning">No forecast</x-filament::badge>
                        Projected month total: the linear projection of the month to date (Cost Explorer gave no forecast: {{ $snapshot->forecast?->outcome->message }}).
                    @endif
                </p>
                @if ($snapshot->lastMonth !== null && ! $snapshot->lastMonth->outcome->isOk())
                    <p class="io-muted" style="margin-top: .5rem;">Last month could not be read: {{ $snapshot->lastMonth->outcome->message }}</p>
                @endif
            </x-filament::section>

            <x-filament::section collapsible persist-collapsed collapse-id="ops-costs-services">
                <x-slot name="heading">By service</x-slot>
                <div class="io-scroll">
                    <table class="io-table" data-costs-table>
                        <thead>
                            <tr>
                                <th>Service</th>
                                <th class="io-num">Month to date</th>
                                <th class="io-num">Estimated month</th>
                                <th class="io-num">Last month</th>
                                <th class="io-num">Δ vs last month</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($report->services as $row)
                                <tr wire:key="costs-service-{{ md5($row->service) }}">
                                    <td @class(['io-muted' => $row->service === \LaravelAwsOps\Costs\CostReport::OtherLabel])>{{ $row->service }}</td>
                                    <td class="io-num">{{ $usd($row->monthToDate) }}</td>
                                    <td class="io-num">{{ $usd($row->estimatedMonth) }}</td>
                                    <td class="io-num">{{ $usd($row->lastMonth) }}</td>
                                    <td class="io-num" @style(['color: #dc2626' => $row->change()?->isPositive() ?? false])>
                                        {{ $usd($row->change(), signed: true) }}
                                        @if ($row->changePercent() !== null)
                                            <span class="io-muted">({{ \LaravelAwsOps\Costs\Usd::percent($row->changePercent()) }})</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="io-muted">No costs this month or last.</td></tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr style="font-weight: 600;">
                                <td>{{ $report->totals->service }}</td>
                                <td class="io-num">{{ $usd($report->totals->monthToDate) }}</td>
                                <td class="io-num">{{ $usd($report->totals->estimatedMonth) }}</td>
                                <td class="io-num">{{ $usd($report->totals->lastMonth) }}</td>
                                <td class="io-num">{{ $usd($report->totals->change(), signed: true) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p class="io-muted" style="margin-top: .75rem;">
                    Estimated month per service: month to date × {{ $report->daysInMonth }} days ÷ {{ $report->daysElapsed }} {{ $report->daysElapsed === 1 ? 'day' : 'days' }} elapsed (today counted as a full day), a linear projection;
                    its total can differ from the forecast above, which is Cost Explorer's own. Services under $0.01 in every column are summed into Other.
                </p>
            </x-filament::section>

            @if ($chart = $this->dailyChart())
                <x-filament::section collapsible persist-collapsed collapse-id="ops-costs-daily">
                    <x-slot name="heading">Daily cost</x-slot>
                    @php($chartOptions = ['maintainAspectRatio' => false, 'interaction' => ['mode' => 'index', 'intersect' => false], 'plugins' => ['legend' => ['display' => false]], 'scales' => ['y' => ['beginAtZero' => true]]])
                    <div wire:key="ops-costs-daily-{{ md5(json_encode($chart)) }}" style="height: 14rem;">
                        <div
                            x-load
                            x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
                            wire:ignore
                            x-data="chart({ cachedData: @js($chart), options: @js($chartOptions), type: 'bar' })"
                            class="fi-wi-chart-canvas-ctn"
                            style="height: 100%;"
                        >
                            <canvas x-ref="canvas" role="img" aria-label="Daily cost" style="width: 100%; height: 100%;"></canvas>
                            <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
                            <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
                            <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
                            <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
                        </div>
                    </div>
                </x-filament::section>
            @elseif ($snapshot->daily !== null)
                @include('ops::partials.read-state', ['outcome' => $snapshot->daily->outcome])
            @endif
        @endif
    </div>
    @endif
</x-filament-panels::page>
