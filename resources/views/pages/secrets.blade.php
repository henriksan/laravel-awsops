<x-filament-panels::page>
    @include('ops::partials.styles')
    <style>
        .io-switch { display: inline-flex; gap: .125rem; padding: .25rem; border-radius: .6rem; border: 1px solid rgba(127,127,127,.22); background: rgba(127,127,127,.04); }
        .io-switch button { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; padding: .3rem .7rem; border-radius: .4rem; opacity: .75; }
        .io-switch button:hover { opacity: 1; background: rgba(127,127,127,.1); }
        .io-switch button.io-switch-on { opacity: 1; background: #2563eb; color: #fff; }
    </style>

    @php($hosting = $this->hostingAppId())
    @php($managed = $this->managed())
    @php($outcome = $this->outcome())
    @php($unlocked = $this->actionsUnlocked())

    <div class="io-stack">
        <x-filament::section>
            @if ($hosting === null)
                <div class="io-row" data-secrets-not-configured>
                    <x-filament::badge color="gray">Not configured</x-filament::badge>
                    <span>{{ \LaravelAwsOps\Actions\NodeActions::NoHostingApp }} Secrets are edited only on this console's own app.</span>
                </div>
            @else
                <p data-secrets-hosting-app>Secrets of this console's app: <span class="io-mono">{{ $hosting }}</span></p>
                <div class="io-row" style="justify-content: space-between; margin-top: .5rem;">
                    <div class="io-switch" role="group" aria-label="Secret">
                        @foreach ($this->secretOptions() as $key => $option)
                            <button
                                type="button"
                                wire:click="$set('selected', @js($key))"
                                aria-pressed="{{ $key === $selected ? 'true' : 'false' }}"
                                @class(['io-switch-on' => $key === $selected])
                            >{{ $option->label }}</button>
                        @endforeach
                    </div>
                    @if ($managed)
                        <span class="io-muted">
                            <span class="io-mono">{{ $managed->secretId }}</span>@if ($changedAt = $this->changedAt()) · last changed {{ $changedAt }}@endif
                        </span>
                    @endif
                </div>
                <p class="io-muted" style="margin-top: .5rem;">
                    One JSON object of KEY → value; the app reads each key at task start, so a change applies when its tasks restart.
                </p>
                <p class="io-muted" style="margin-top: .5rem;" data-legend>
                    Values of keys that look secret (a name containing {{ implode(', ', $this->sensitiveKeys()->patterns) }}, except names ending in _ID; or a URL with a user or password in it) are masked: "••••" and, for values of 12 characters or more, their last four. Others are shown in full.
                </p>
            @endif
        </x-filament::section>

        @if ($hosting === null)
            {{-- Nothing is read or written without a hosting app. --}}
        @elseif ($managed === null)
            <x-filament::section>
                <span class="io-muted">No secrets are configured for {{ $hosting }} (ops.aws.apps.{{ $hosting }}.secrets).</span>
            </x-filament::section>
        @elseif (! $outcome?->isOk())
            <x-filament::section>
                <div class="io-row">
                    <x-filament::badge color="warning">{{ $outcome?->isNotPermitted() ? 'Not permitted' : 'Unavailable' }}</x-filament::badge>
                    <span>{{ $outcome?->message }}</span>
                </div>
                @if ($outcome?->isNotPermitted())
                    <p class="io-muted" style="margin-top: .5rem;">The console's task role needs secretsmanager:GetSecretValue and secretsmanager:PutSecretValue on {{ $managed->secretId }}.</p>
                @endif
            </x-filament::section>
        @else
            @if ($restartPending)
                <x-filament::section>
                    <div class="io-row" data-restart-prompt>
                        <x-filament::badge color="warning">Not applied yet</x-filament::badge>
                        <span>Restart {{ $managed->restartServiceName() }} to apply.</span>
                        {{ $this->restartServiceAction }}
                        @unless ($this->canRestart())
                            <span class="io-muted">Restarting needs {{ \LaravelAwsOps\Console\ConsolePermission::Operate->ability() ?? 'the operate permission' }} (or the Nodes page, for someone who has it).</span>
                        @endunless
                    </div>
                    @if ($managed->note)
                        <p class="io-muted" style="margin-top: .5rem;">{{ $managed->note }}</p>
                    @endif
                </x-filament::section>
            @endif

            @if ($this->isStale())
                <x-filament::section>
                    <div class="io-row">
                        <x-filament::badge color="danger">Changed meanwhile</x-filament::badge>
                        <span>{{ \LaravelAwsOps\Secrets\SecretEditor::ConflictMessage }}</span>
                        <x-filament::button size="sm" color="gray" wire:click="reload">Reload</x-filament::button>
                    </div>
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">Change a key</x-slot>
                @if (! $unlocked)
                    @include('ops::partials.step-up', ['message' => 'Changing a secret needs a step-up:'])
                @else
                    {{--
                        The value input has no wire:model: it is read and cleared on submit and sent only as saveValue's argument.
                        A password field, empty, for a sensitive key; a text field, pre-filled with the current value, for any other.
                    --}}
                    @php($secretField = $this->valueFieldIsSecret())
                    <form
                        class="io-row"
                        x-data
                        x-on:submit.prevent="const value = $refs.secretValue.value; $refs.secretValue.value = ''; $wire.saveValue(value)"
                    >
                        <x-filament::input.wrapper>
                            <x-filament::input type="text" placeholder="KEY_NAME" autocomplete="off" spellcheck="false" wire:model.live.debounce.500ms="newKey" class="io-mono" maxlength="128" />
                        </x-filament::input.wrapper>
                        <x-filament::input.wrapper wire:key="value-field-{{ $secretField ? 'secret' : 'plain' }}-{{ md5($newKey) }}">
                            @if ($secretField)
                                <x-filament::input type="password" x-ref="secretValue" placeholder="New value" autocomplete="new-password" data-lpignore="true" data-value-field="secret" />
                            @else
                                <x-filament::input type="text" x-ref="secretValue" placeholder="New value" autocomplete="off" spellcheck="false" class="io-mono" data-value-field="plain" value="{{ $this->prefillValue() ?? '' }}" />
                            @endif
                        </x-filament::input.wrapper>
                        <x-filament::button type="submit" :disabled="$this->isStale()">Save</x-filament::button>
                    </form>
                    <p class="io-muted" style="margin-top: .5rem;">
                        Adds the key, or replaces its value if it exists. One key per save; works for five minutes from your step-up and is audited (key name only, never the value). A key that looks secret gets a password field.
                    </p>
                    @if ($formError)
                        <p class="io-muted" style="color: #dc2626;" data-form-error>{{ $formError }}</p>
                    @endif
                @endif
            </x-filament::section>

            @php($rows = $this->rows())
            <x-filament::section>
                <x-slot name="heading">Keys</x-slot>
                <div class="io-row" style="margin-bottom: .75rem;">
                    <x-filament::input.wrapper>
                        <x-filament::input type="search" placeholder="Search keys and values" wire:model.live.debounce.300ms="search" />
                    </x-filament::input.wrapper>
                </div>
                @if ($rows === [])
                    <span class="io-muted">{{ trim($search) === '' ? 'No keys yet.' : 'No key matches.' }}</span>
                @else
                    <div class="io-scroll">
                        <table class="io-table">
                            <thead>
                                <tr><th>Key</th><th>Value</th><th></th></tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $key => $entry)
                                    <tr wire:key="secret-key-{{ $key }}">
                                        <td class="io-mono">{{ $key }}</td>
                                        <td @class(['io-mono', 'io-muted' => $entry['sensitive']]) style="white-space: pre-wrap; word-break: break-all;">{{ $entry['display'] }}@if ($entry['sensitive']) <x-filament::badge color="gray" size="sm">masked</x-filament::badge>@endif</td>
                                        <td>
                                            @if ($unlocked)
                                                <div class="io-row">
                                                    <x-filament::button size="sm" color="gray" icon="heroicon-o-pencil-square" wire:click="editKey(@js((string) $key))">Replace</x-filament::button>
                                                    {{ ($this->deleteKeyAction)(['key' => (string) $key]) }}
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
