{{--
    The step-up form of a page using ConfirmsStepUp: a TOTP code, and
    "Confirm with passkey" when one is offered. $message says what the
    step-up unlocks; $passkeyOffered defaults to the current operator's.
--}}
@php
    $passkeyOffered ??= app(\LaravelAwsOps\Security\Passkeys::class)->offeredTo(app(\LaravelAwsOps\Contracts\Operators::class)->current());
    $message ??= 'This needs a step-up:';
@endphp
<div x-data x-on:ops-stepped-up.document="$wire.$refresh()">
    <form wire:submit="confirmStepUp" class="io-row">
        <span>{{ $message }}</span>
        <x-filament::input.wrapper>
            <x-filament::input type="text" inputmode="numeric" autocomplete="one-time-code" placeholder="Authenticator code" wire:model="stepUpCode" />
        </x-filament::input.wrapper>
        <x-filament::button type="submit">Unlock for {{ intdiv(\LaravelAwsOps\Security\StepUp::MaxAgeSeconds, 60) }} minutes</x-filament::button>
        @if ($passkeyOffered)
            @include('ops::partials.step-up-passkey')
        @endif
    </form>
    @if (! empty($stepUpError))
        <p class="io-muted">{{ $stepUpError }}</p>
    @endif
</div>
