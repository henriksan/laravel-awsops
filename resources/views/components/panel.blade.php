{{--
    A titled group of cards: <x-ops::panel title icon
    :link="['label' => ..., 'url' => ...]">cards</x-ops::panel>.
--}}
@props(['title', 'icon', 'link' => null])
<section class="io-panel">
    <div class="io-panel-head">
        <div class="io-panel-title">
            <span class="io-panel-icon"><x-filament::icon :icon="$icon" style="width: 1.1rem; height: 1.1rem;" /></span>
            <h2>{{ $title }}</h2>
        </div>
        @if ($link !== null)
            <x-filament::button tag="a" :href="$link['url']" color="gray" outlined size="sm" icon="heroicon-m-arrow-up-right" icon-position="after">
                {{ $link['label'] }}
            </x-filament::button>
        @endif
    </div>
    {{ $slot }}
</section>
