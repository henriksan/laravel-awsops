@php
    $fleet = \LaravelAwsOps\Connections\FleetRow::fromArray($fleetRow ?? []);
    $fleetStatus = \LaravelAwsOps\Fleet\AppStatus::from($fleet->status);
    $fleetLoading = $fleet->reach === 'loading';
    $fleetDash = $fleetLoading ? '' : '—';
@endphp
<div role="row" wire:key="fleet-{{ $fleet->key }}" data-fleet-row="{{ $fleet->key }}" data-fleet-reach="{{ $fleet->reach }}" @if (isset($fleetInit)) wire:init="{{ $fleetInit }}" @endif>
    <div role="cell">
        <a class="fi-link" href="{{ \LaravelAwsOps\Filament\Pages\Queues::getUrl(['app' => $fleet->key], panel: \LaravelAwsOps\Filament\ConsolePanelProvider::PanelId) }}">{{ $fleet->name !== '' ? $fleet->name : $fleet->key }}</a>
        <br><span class="io-mono io-muted">{{ $fleet->key }}</span> <span class="io-muted">{{ $fleet->environment }}</span>
        <x-filament::badge :color="$fleetStatus->color()">{{ $fleetStatus->label() }}</x-filament::badge>
    </div>
    <div role="cell" data-fleet-health>
        @if ($fleetLoading)
            <span class="io-muted">Loading…</span>
        @else
            <div class="io-row">
                @if ($fleet->database !== null)
                    <x-filament::badge :color="$fleet->database === 'ok' ? 'success' : 'danger'">Database {{ $fleet->database }}</x-filament::badge>
                @endif
                @if ($fleet->cache !== null)
                    <x-filament::badge :color="$fleet->cache === 'ok' ? 'success' : 'danger'">Cache {{ $fleet->cache }}</x-filament::badge>
                @endif
                @switch ($fleet->reach)
                    @case ('unreachable')
                        <x-filament::badge color="danger">{{ $fleet->note ?? 'Unreachable' }}</x-filament::badge>
                        @break
                    @case ('not_answering')
                        <x-filament::badge color="danger">Not answering, {{ $fleet->note ?? 'retry later' }}</x-filament::badge>
                        @break
                    @case ('slow')
                        <x-filament::badge color="warning">{{ $fleet->note }}</x-filament::badge>
                        @break
                    @case ('refused')
                        <x-filament::badge color="gray">Not read</x-filament::badge> <span class="io-muted">{{ $fleet->note }}</span>
                        @break
                    @case ('untrusted')
                        <x-filament::badge color="danger">Not called</x-filament::badge> <span class="io-muted">{{ $fleet->note }}</span>
                        @break
                    @case ('untrusted_answer')
                        <x-filament::badge color="danger">Answer not trusted</x-filament::badge> <span class="io-muted">{{ $fleet->note }}</span>
                        @break
                    @case ('degraded')
                        <x-filament::badge color="warning">Degraded</x-filament::badge>
                        @break
                @endswitch
            </div>
            @if ($fleet->note !== null && in_array($fleet->reach, ['ok', 'degraded'], true))
                <p class="io-muted" style="margin-top: .25rem;">{{ $fleet->note }}</p>
            @endif
        @endif
    </div>
    <div role="cell" data-fleet-queue-depth>{{ $fleet->queueDepth ?? $fleetDash }}</div>
    <div role="cell" data-fleet-failed-jobs>{{ $fleet->failedJobs ?? $fleetDash }}</div>
    <div role="cell" data-fleet-error-rate>
        @if (! $fleet->isLocal())
            <span title="APM per app arrives with Sprint 8">—</span>
        @elseif ($fleet->errorRate !== null)
            {{ number_format($fleet->errorRate * 100, 1) }} %
        @else
            {{ $fleetDash }}
        @endif
    </div>
    <div role="cell" data-fleet-deploy><span class="io-mono">{{ $fleet->deployCommit ?? $fleetDash }}</span></div>
    <div role="cell" data-fleet-alarms>
        @if (($fleetAlarms ?? null) === null)
            @unless ($fleetLoading)
                <span class="io-muted">…</span>
            @endunless
        @elseif ($fleetAlarms['count'] !== null)
            <x-filament::badge :color="$fleetAlarms['count'] > 0 ? 'danger' : 'success'">{{ $fleetAlarms['count'] }}</x-filament::badge>
        @else
            <span class="io-muted">{{ $fleetAlarms['note'] ?? 'unavailable' }}</span>
        @endif
    </div>
</div>
