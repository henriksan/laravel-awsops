{{--
    A bare Chart.js canvas through Filament's own chart component (the one its
    chart widgets load). $label: its accessible name; $type: line or bar;
    $chart: ['labels' => list, 'datasets' => list] in Chart.js form; $options:
    extra Chart.js options; $height. The key changes with the data, so
    Livewire replaces the canvas when the environment or range changes instead of
    keeping the old chart.
--}}
@php
    // No animation key: Filament's component sets animation.duration (0) itself,
    // and `animation: false` makes it throw before the chart is drawn.
    $options = array_replace_recursive([
        'maintainAspectRatio' => false,
        'interaction' => ['mode' => 'index', 'intersect' => false],
        'plugins' => ['legend' => ['display' => count($chart['datasets']) > 1]],
        'scales' => ['y' => ['beginAtZero' => true]],
    ], $options ?? []);
@endphp
<div wire:key="apm-chart-{{ md5($label.json_encode($chart)) }}" style="height: {{ $height ?? '14rem' }};">
    <div
        x-load
        x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
        wire:ignore
        x-data="chart({ cachedData: @js($chart), options: @js($options), type: @js($type ?? 'line') })"
        class="fi-wi-chart-canvas-ctn"
        style="height: 100%;"
    >
        <canvas x-ref="canvas" role="img" aria-label="{{ $label }}" style="width: 100%; height: 100%;"></canvas>
        <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
        <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
        <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
        <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
    </div>
</div>
