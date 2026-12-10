<x-filament-panels::page>
    @include('ops::partials.styles')

    <div class="io-stack">
    @php($appDatabase = $this->appDatabase())
    <div data-ops-app-state="database">
        @if (! $appDatabase->isOk())
            @include('ops::partials.read-state', ['outcome' => $appDatabase])
        @else
            @php($databaseData = $appDatabase->data)
            <x-filament::section>
                <x-slot name="heading">Database of {{ $this->appName() }}</x-slot>
                <x-slot name="description">Connection <span class="io-mono">{{ $databaseData['connection'] ?? '—' }}</span> · driver <span class="io-mono">{{ $databaseData['driver'] ?? '—' }}</span></x-slot>
                <table class="io-table">
                    <tbody>
                        <tr><td>Server version</td><td class="io-mono">{{ $databaseData['server_version'] ?? '—' }}</td></tr>
                        <tr><td>Size</td><td class="io-mono">{{ is_int($databaseData['size_bytes'] ?? null) ? \Illuminate\Support\Number::fileSize($databaseData['size_bytes'], 1) : '—' }}</td></tr>
                    </tbody>
                </table>
                @if (! is_array($databaseData['slow_queries'] ?? null))
                    <p class="io-muted" style="margin-top: .75rem;">The server keeps no statement statistics this console can read.</p>
                @elseif ($databaseData['slow_queries'] === [])
                    <p class="io-muted" style="margin-top: .75rem;">No statements recorded.</p>
                @else
                    <div class="io-scroll" style="margin-top: .75rem;">
                        <table class="io-table">
                            <thead><tr><th>Slowest statements (literals as ?)</th><th>Calls</th><th>Avg ms</th></tr></thead>
                            <tbody>
                                @foreach ($databaseData['slow_queries'] as $query)
                                    <tr>
                                        <td class="io-mono">{{ $query['statement'] ?? '' }}</td>
                                        <td>{{ $query['calls'] ?? 0 }}</td>
                                        <td>{{ $query['avg_ms'] ?? 0 }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>

    @php($notConfigured = $this->notConfigured())
    @php($status = $notConfigured === null ? $this->status() : null)

    @if ($status === null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured ?? \LaravelAwsOps\Support\ReadOutcome::unavailable('No app is shown.')])
    @else
    <div wire:poll.30s class="io-stack">
        @php($cluster = $status['cluster'])

        @if (! $cluster->isOk())
            @include('ops::partials.read-state', ['outcome' => $cluster])
        @else
            <x-filament::section>
                <x-slot name="heading">
                    <span class="io-row">
                        Aurora
                        <span class="io-mono io-muted">{{ $cluster->data->identifier }}</span>
                        <x-filament::badge :color="$cluster->data->status === 'available' ? 'success' : 'warning'">{{ $cluster->data->status }}</x-filament::badge>
                    </span>
                </x-slot>
                <p>
                    {{ $cluster->data->engine }} {{ $cluster->data->engineVersion }}
                    @if ($cluster->data->minAcu !== null)
                        · Serverless v2 {{ $cluster->data->minAcu }}–{{ $cluster->data->maxAcu }} ACU
                    @endif
                </p>
                <table class="io-table" style="margin-top: .75rem;">
                    <thead><tr><th>Instance</th><th>Role</th><th>Status</th><th>Class</th><th>AZ</th></tr></thead>
                    <tbody>
                        @foreach ($cluster->data->instances as $instance)
                            <tr>
                                <td class="io-mono">{{ $instance->identifier }}</td>
                                <td>{{ $instance->isWriter ? 'writer' : 'reader' }}</td>
                                <td>{{ $instance->status }}</td>
                                <td>{{ $instance->instanceClass }}</td>
                                <td>{{ $instance->availabilityZone }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-filament::section>
        @endif

        @if ($status['metrics'] !== null)
            @include('ops::partials.metrics', ['metrics' => $status['metrics']])
        @endif
    </div>
    @endif
    </div>
</x-filament-panels::page>
