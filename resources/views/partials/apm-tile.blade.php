{{-- One figure of an Application page: $label, $value, $warn (red when true). --}}
<div class="io-tile">
    <div class="io-muted io-tile-label">{{ $label }}</div>
    <div class="io-tile-value" @style(['color: #dc2626' => $warn ?? false])>{{ $value }}</div>
</div>
