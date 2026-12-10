{{--
    One metric card: a label, the headline figure, a legend of
    ['label', 'value', 'color', 'warn'?] figures, its chart or body in the
    slot, and the range's ends underneath (:from and :to, optional dates).
--}}
@props(['label', 'value', 'from' => null, 'to' => null, 'legend' => [], 'warn' => false])
<div class="io-card">
    <div class="io-card-head">
        <div>
            <div class="io-label">{{ $label }}</div>
            <div class="io-big" @style(['color: #e11d48' => $warn])>{{ $value }}</div>
        </div>
        @if ($legend !== [])
            <div class="io-legend">
                @foreach ($legend as $item)
                    <div>
                        <div class="io-label"><span class="io-mark" style="background: {{ $item['color'] }};"></span>{{ $item['label'] }}</div>
                        <div class="io-big io-big-sm" @style(['color: #e11d48' => $item['warn'] ?? false])>{{ $item['value'] }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
    <div class="io-card-body">{{ $slot }}</div>
    @if ($from !== null && $to !== null)
        <div class="io-card-foot">
            <span>{{ $from->format('M j, Y, H:i') }} UTC</span>
            <span>{{ $to->format('M j, Y, H:i') }} UTC</span>
        </div>
    @endif
</div>
