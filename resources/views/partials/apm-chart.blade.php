{{--
    A chart in a section: $heading; $type, $chart, $options, $height as
    partials.apm-canvas takes them.
--}}
<x-filament::section :heading="$heading">
    @include('ops::partials.apm-canvas', ['label' => $heading, 'type' => $type ?? 'line', 'chart' => $chart, 'options' => $options ?? [], 'height' => $height ?? '14rem'])
</x-filament::section>
