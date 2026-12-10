<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div wire:poll.60s class="io-stack" data-ops-app-state="apm">
        @php($scope = $this->scope())
        @include('ops::partials.apm-scope', ['scope' => $scope])

        <div class="io-row">
            @foreach ($this->statusOptions() as $value => $label)
                <x-filament::button size="sm" :color="$status === $value ? 'primary' : 'gray'" wire:click="$set('status', '{{ $value }}')">{{ $label }}</x-filament::button>
            @endforeach
        </div>

        @php($issues = $this->issueRows())

        @if (! $issues->isOk())
            @include('ops::partials.read-state', ['outcome' => $issues])
        @else
            <x-filament::section heading="Issues seen in this range">
                @if ($issues->data === [])
                    <p class="io-muted">No {{ $status === 'all' ? '' : $status }} issues seen in this range.</p>
                @else
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead><tr><th>Issue</th><th>Status</th><th class="io-num">In range</th><th class="io-num">All time</th><th>First seen</th><th>Last seen</th></tr></thead>
                            <tbody>
                                @foreach ($issues->data as $issue)
                                    <tr>
                                        <td>
                                            <a class="io-link io-mono" href="{{ $this->issueUrl($issue['id']) }}">{{ $issue['class'] }}</a>
                                            @if ($issue['type'] === 'performance')
                                                <x-filament::badge color="warning" size="sm">{{ $issue['subtype'] ?? 'performance' }}</x-filament::badge>
                                            @endif
                                            <div class="io-muted io-clip" title="{{ $issue['message'] }}">{{ $issue['message'] }}</div>
                                        </td>
                                        <td><x-filament::badge :color="match ($issue['status']) { 'open' => 'danger', 'resolved' => 'success', default => 'gray' }">{{ $issue['status'] }}</x-filament::badge></td>
                                        <td class="io-num">{{ number_format($issue['in_range']) }}</td>
                                        <td class="io-num">{{ number_format($issue['occurrences']) }}</td>
                                        <td class="io-muted">{{ substr($issue['first_seen'], 0, 16) }}</td>
                                        <td>{{ substr($issue['last_seen'], 0, 16) }}</td>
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
