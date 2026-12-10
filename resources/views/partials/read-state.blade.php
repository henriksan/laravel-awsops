{{-- A read that returned no data: not permitted, or unavailable. --}}
<x-filament::section>
    <div class="io-row">
        <x-filament::badge :color="$outcome->isNotPermitted() ? 'danger' : 'warning'">
            {{ $outcome->isNotPermitted() ? 'Not permitted' : 'Unavailable' }}
        </x-filament::badge>
        <span>{{ $outcome->message }}</span>
    </div>
</x-filament::section>
