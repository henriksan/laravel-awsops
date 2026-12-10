{{-- $metrics: ReadOutcome<list<MetricReading>> --}}
@if (! $metrics->isOk())
    @include('ops::partials.read-state', ['outcome' => $metrics])
@else
    <x-filament::section heading="Metrics (last hour)">
        <table class="io-table">
            <thead><tr><th>Metric</th><th>Latest</th><th>Highest</th><th>At</th></tr></thead>
            <tbody>
                @forelse ($metrics->data as $reading)
                    <tr>
                        <td>{{ $reading->spec->label }}</td>
                        <td>
                            @if ($reading->isWarning())
                                <x-filament::badge color="danger">{{ $reading->latestFormatted() }}</x-filament::badge>
                            @else
                                {{ $reading->latestFormatted() }}
                            @endif
                        </td>
                        <td>{{ $reading->maxFormatted() }}</td>
                        <td class="io-muted">{{ $reading->at?->format('H:i') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="io-muted">No metrics.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>
@endif
