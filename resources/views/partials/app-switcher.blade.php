{{-- The top bar's app switcher (Filament\AppSwitcher): links only, no app is called. --}}
<div class="fi-ops-app-switcher" data-app-switcher>
    <x-filament::dropdown placement="bottom-start">
        <x-slot name="trigger">
            <x-filament::button color="gray" size="sm" icon="heroicon-o-squares-2x2" outlined data-app-switcher-trigger>
                @if ($active !== null)
                    {{ $active['name'] }} <span class="io-mono" style="opacity: .7;">{{ $active['key'] }}</span>
                @else
                    Choose an app
                @endif
            </x-filament::button>
        </x-slot>

        <x-filament::dropdown.list>
            @foreach ($entries as $entry)
                <x-filament::dropdown.list.item
                    tag="a"
                    :href="$entry['url']"
                    :color="$entry['current'] ? 'primary' : 'gray'"
                    data-app-switcher-entry="{{ $entry['key'] }}"
                    :data-app-switcher-current="$entry['current'] ? 'true' : null"
                >
                    <span style="display: inline-flex; align-items: center; gap: .5rem;">
                        <span>{{ $entry['name'] }}</span>
                        <span class="io-mono" style="opacity: .7;">{{ $entry['key'] }}</span>
                        <span style="opacity: .7;">{{ $entry['environment'] }}</span>
                        <x-filament::badge :color="$entry['color']" size="sm" data-app-switcher-status="{{ $entry['status'] }}">{{ $entry['status'] }}</x-filament::badge>
                    </span>
                </x-filament::dropdown.list.item>
            @endforeach
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
