<x-filament-panels::page>
    @include('ops::partials.styles')

    @php($notConfigured = $this->notConfigured())
    @php($queues = $notConfigured === null ? $this->queues() : null)

    @if ($queues === null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured ?? \LaravelAwsOps\Support\ReadOutcome::unavailable('No app is shown.')])
    @else
    <div wire:poll.15s class="io-stack">
        @if (! $queues->isOk())
            @include('ops::partials.read-state', ['outcome' => $queues])
        @else
            <x-filament::section>
                <x-slot name="heading">
                    <span class="io-row">Queues <span class="io-muted">as of {{ now()->format('H:i:s') }} UTC</span></span>
                </x-slot>
                <table class="io-table">
                    <thead><tr><th>Service</th><th>Queue</th><th>Waiting</th><th>Delayed</th><th>Running (reserved)</th></tr></thead>
                    <tbody>
                        @forelse ($queues->data as $depth)
                            <tr>
                                <td>{{ $depth->label }}</td>
                                <td class="io-mono">{{ $depth->queue }}</td>
                                <td>{{ number_format($depth->pending) }}</td>
                                <td>{{ number_format($depth->delayed) }}</td>
                                <td>{{ number_format($depth->reserved) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="io-muted">This app has no queues configured.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </x-filament::section>
        @endif
    </div>
    @endif
</x-filament-panels::page>
