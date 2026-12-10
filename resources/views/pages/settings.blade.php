<x-filament-panels::page>
    @include('ops::partials.styles')

    @php($unlocked = $this->actionsUnlocked())

    <div class="io-stack">
        <x-filament::section>
            <span class="io-muted">
                A value saved here wins over config/env, and every process of this app picks it up within {{ \LaravelAwsOps\Settings\SettingsOverlay::CheckSeconds }} seconds.
                Reset puts the config value back. Every change needs a step-up and is audited.
            </span>
            @if (! $unlocked)
                <div style="margin-top: .75rem;">
                    @include('ops::partials.step-up', ['message' => 'Changing settings needs a step-up:'])
                </div>
            @endif
            @if ($formError)
                <p class="io-muted" style="color: #dc2626; margin-top: .5rem;" data-form-error>{{ $formError }}</p>
            @endif
        </x-filament::section>

        @foreach ($this->groups() as $group => $definitions)
            <x-filament::section>
                <x-slot name="heading">{{ $group }}</x-slot>

                @if ($group === \LaravelAwsOps\Settings\OpsSettings::GroupInfraMode)
                    <div class="io-row" style="margin-bottom: 1rem;" data-token-status>
                        <span style="font-weight: 600;">GitHub token</span>
                        @if ($this->hasToken())
                            <x-filament::badge color="success">Set</x-filament::badge>
                            @if ($expiry = $this->tokenExpiry())
                                <span class="io-muted">expires {{ $expiry }}</span>
                            @endif
                        @else
                            <x-filament::badge color="gray">Not set</x-filament::badge>
                        @endif
                        <span class="io-muted">Fine-grained, on the repository below only: Actions read/write, Contents read. Never shown once saved.</span>
                    </div>
                    @if ($unlocked)
                        {{-- No wire:model: the token is read and cleared on submit and sent only as saveToken's argument. --}}
                        <form
                            class="io-row"
                            style="margin-bottom: 1rem;"
                            x-data
                            x-on:submit.prevent="const value = $refs.token.value; $refs.token.value = ''; $wire.saveToken(value)"
                        >
                            <x-filament::input.wrapper>
                                <x-filament::input type="password" x-ref="token" placeholder="github_pat_…" autocomplete="new-password" data-lpignore="true" />
                            </x-filament::input.wrapper>
                            <x-filament::button type="submit">{{ $this->hasToken() ? 'Replace token' : 'Save token' }}</x-filament::button>
                            @if ($this->hasToken())
                                <x-filament::button color="danger" wire:click="clearToken" wire:confirm="Remove the GitHub token? The Infra mode page stops working until a new one is saved.">Remove token</x-filament::button>
                            @endif
                        </form>
                    @endif
                @endif

                <form wire:submit="save(@js($group))">
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead>
                                <tr><th>Setting</th><th>Value</th><th>From</th><th></th></tr>
                            </thead>
                            <tbody>
                                @foreach ($definitions as $definition)
                                    @php($field = \LaravelAwsOps\Filament\Pages\Settings::fieldId($definition->key))
                                    @php($stored = $this->isStored($definition->key))
                                    <tr data-setting="{{ $definition->key }}">
                                        <td style="min-width: 14rem;">
                                            <div style="font-weight: 600;">{{ $definition->label }}</div>
                                            <div class="io-muted">{{ $definition->help }}</div>
                                            <div class="io-mono io-muted">{{ $definition->key }}</div>
                                            @if ($definition->restart)
                                                <x-filament::badge color="warning" data-restart>Applies after a restart</x-filament::badge>
                                            @endif
                                        </td>
                                        <td style="min-width: 16rem;">
                                            @if ($definition->type === \LaravelAwsOps\Settings\SettingType::Bool)
                                                <x-filament::input.wrapper>
                                                    <x-filament::input.select wire:model="inputs.{{ $field }}" :disabled="! $unlocked">
                                                        <option value="true">true</option>
                                                        <option value="false">false</option>
                                                    </x-filament::input.select>
                                                </x-filament::input.wrapper>
                                            @elseif ($definition->type === \LaravelAwsOps\Settings\SettingType::Choice)
                                                <x-filament::input.wrapper>
                                                    <x-filament::input.select wire:model="inputs.{{ $field }}" :disabled="! $unlocked">
                                                        <option value="">(none)</option>
                                                        @foreach ($definition->options() as $option)
                                                            <option value="{{ $option }}">{{ $option }}</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                </x-filament::input.wrapper>
                                            @else
                                                <x-filament::input.wrapper>
                                                    <x-filament::input type="text" class="io-mono" autocomplete="off" spellcheck="false" wire:model="inputs.{{ $field }}" :disabled="! $unlocked" />
                                                </x-filament::input.wrapper>
                                                @if ($definition->type === \LaravelAwsOps\Settings\SettingType::Subset)
                                                    <div class="io-muted">Any of: {{ implode(', ', $definition->options()) }}</div>
                                                @elseif ($definition->type === \LaravelAwsOps\Settings\SettingType::List)
                                                    <div class="io-muted">Separate with commas.</div>
                                                @endif
                                            @endif
                                        </td>
                                        <td>
                                            @if ($stored)
                                                <x-filament::badge color="primary">This page</x-filament::badge>
                                            @else
                                                <x-filament::badge color="gray">Config</x-filament::badge>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($stored && $unlocked)
                                                <x-filament::button size="sm" color="gray" wire:click="resetKey(@js($definition->key))">Reset</x-filament::button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($unlocked)
                        <div class="io-row" style="margin-top: .75rem;">
                            <x-filament::button type="submit">Save {{ strtolower($group) }}</x-filament::button>
                        </div>
                    @endif
                </form>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
