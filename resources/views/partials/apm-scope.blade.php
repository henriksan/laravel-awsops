{{-- The environment picker and range switch of an Application page ($scope: ApmScope). --}}
<div class="io-row" style="justify-content: space-between;">
    <div class="io-row">
        <x-filament::input.wrapper>
            <x-filament::input.select wire:model.live="environment" aria-label="Environment">
                @foreach ($this->environmentOptions() as $option)
                    <option value="{{ $option }}" @selected($option === $scope->environment)>{{ $option }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <span class="io-muted io-mono-sm">
            {{ $scope->from->format('M j, H:i') }} – {{ $scope->to->format('M j, H:i') }} UTC
        </span>
    </div>
    <div class="io-switch" role="group" aria-label="Range">
        @foreach ($this->rangeOptions() as $value => $label)
            <button
                type="button"
                wire:click="$set('range', @js($value))"
                title="{{ $label }}"
                aria-pressed="{{ $value === $scope->range->value ? 'true' : 'false' }}"
                @class(['io-switch-on' => $value === $scope->range->value])
            >{{ \LaravelAwsOps\Apm\ApmRange::from($value)->shortLabel() }}</button>
        @endforeach
    </div>
</div>
