<x-filament-panels::page>
    @include('ops::partials.styles')
    <style>
        .io-fleet { display: table; width: 100%; border-collapse: collapse; font-size: .875rem; }
        .io-fleet [role="row"] { display: table-row; }
        .io-fleet [role="columnheader"] { display: table-cell; text-align: left; font-weight: 600; padding: .4rem .6rem; border-bottom: 1px solid rgba(127,127,127,.3); white-space: nowrap; }
        .io-fleet [role="cell"] { display: table-cell; padding: .4rem .6rem; border-bottom: 1px solid rgba(127,127,127,.15); vertical-align: top; }
        .io-fleet [role="rowgroup"] { display: table-row-group; }
    </style>

    <div class="io-stack">
        <x-filament::section>
            <x-slot name="heading">Apps</x-slot>
            <x-slot name="afterHeader">
                <x-filament::button size="sm" color="gray" icon="heroicon-o-arrow-path" wire:click="refresh" x-on:click="$dispatch('ops-fleet-refresh')" data-fleet-refresh>Refresh</x-filament::button>
            </x-slot>
            <p class="io-muted" style="margin-bottom: .75rem;">Each paired app is read through its agent, all at once, within {{ \LaravelAwsOps\Connections\CircuitBreaker::timeout() }} s; this console's own row loads in a request of its own (side by side on a server with more than one worker).</p>
            <div class="io-scroll">
                <div class="io-fleet" role="table" aria-label="Fleet">
                    <div role="row">
                        <div role="columnheader">App</div>
                        <div role="columnheader">Health</div>
                        <div role="columnheader">Queue depth</div>
                        <div role="columnheader">Failed jobs</div>
                        <div role="columnheader">Error rate</div>
                        <div role="columnheader">Last deploy</div>
                        <div role="columnheader">Open alarms</div>
                    </div>
                    @livewire(\LaravelAwsOps\Filament\Fleet\LocalFleetRow::class)
                    <div role="rowgroup" wire:init="load" data-fleet-remote>
                        @foreach ($this->rows as $remoteRow)
                            @include('ops::partials.fleet-row', ['fleetRow' => $remoteRow, 'fleetAlarms' => $this->alarmsLoaded && array_key_exists('alarmsNote', $remoteRow) ? ['count' => $remoteRow['openAlarms'] ?? null, 'note' => $remoteRow['alarmsNote'] ?? null] : null])
                        @endforeach
                    </div>
                </div>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
