<x-filament-panels::page>
    @include('ops::partials.styles')

    @php($manage = $this->canManage())
    @php($consoleKeyId = $this->consoleKeyId())
    @php($pending = $this->pendingKeyId())
    @php($retiring = $this->retiringKeyId())
    @php($entries = $this->entries())

    <div class="io-stack">
        <x-filament::section>
            <x-slot name="heading">This console</x-slot>
            @if ($consoleKeyId === null)
                <p data-console-fingerprint>No signing key yet: run php artisan ops:keys.</p>
            @else
                <p>Fingerprint: <span class="io-mono" data-console-fingerprint style="word-break: break-all;">{{ $consoleKeyId }}</span></p>
            @endif
            @if ($pending !== null)
                <p class="io-muted" style="margin-top: .5rem;" data-rotation-pending>A rotation is in progress (new key <span class="io-mono">{{ $pending }}</span>); rotate again to continue.</p>
            @endif
            @if ($retiring !== null)
                <p class="io-muted" style="margin-top: .5rem;" data-rotation-retiring>Some apps may still trust the old key <span class="io-mono">{{ $retiring }}</span>; rotate again to finish.</p>
            @endif
            @if ($manage)
                <div class="io-row" style="margin-top: .75rem;">
                    {{ $this->addAppAction }} {{ $this->rotateConsoleKeyAction }}
                </div>
                @if (! $this->isSteppedUp())
                    <div style="margin-top: .75rem;">
                        @include('ops::partials.step-up', ['message' => 'Adding, re-scoping or removing an app and rotating the console key need a step-up:'])
                    </div>
                @endif
            @endif
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Apps</x-slot>
            <div class="io-scroll">
                <table class="io-table">
                    <thead>
                        <tr><th>App</th><th>Environment</th><th>URL</th><th>Status</th><th>Last seen</th><th>Fingerprint</th><th>Scopes</th><th>AWS</th><th></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $app)
                            @php($self = $app->isSelf())
                            <tr wire:key="app-{{ $app->key }}" data-app-row="{{ $app->key }}">
                                <td><span class="io-mono">{{ $app->key }}</span><br><span class="io-muted">{{ $app->name }}</span></td>
                                <td>{{ $app->environment }}</td>
                                <td class="io-mono" style="word-break: break-all;">{{ $self ? 'This console (local)' : $app->base_url }}</td>
                                <td>
                                    <x-filament::badge :color="$app->status->color()">{{ $app->status->label() }}</x-filament::badge>
                                    @if ($app->status === \LaravelAwsOps\Fleet\AppStatus::Untrusted)
                                        @if ($app->untrusted_reason)
                                            <span class="io-muted">{{ $app->untrusted_reason }}</span>
                                        @endif
                                        <p class="io-muted" style="margin-top: .25rem;">Calls stopped: it answered with another key. Remove it and add it again to pair anew.</p>
                                    @endif
                                </td>
                                <td>{{ $self ? '—' : ($app->last_seen_at?->diffForHumans() ?? 'never') }}</td>
                                <td class="io-mono" style="word-break: break-all;">{{ $app->agent_key_id ?? '—' }}</td>
                                <td>
                                    @if ($self)
                                        all (local)
                                    @else
                                        {{ ($app->scopes ?? []) === [] ? 'none' : implode(', ', $app->scopes) }}
                                    @endif
                                </td>
                                <td>
                                    @if ($app->aws_cluster)
                                        <span class="io-mono">{{ $app->aws_cluster }}</span>
                                    @endif
                                    @if ($app->aws_role_arn)
                                        <br><span class="io-mono io-muted">{{ $app->aws_role_arn }}</span>
                                    @endif
                                </td>
                                <td>
                                    @unless ($self)
                                        <div class="io-row">
                                            <x-filament::button size="sm" color="gray" icon="heroicon-o-signal" wire:click="check(@js($app->key))">Check</x-filament::button>
                                            {{ ($this->editScopesAction)(['app' => $app->key]) }}
                                            {{ ($this->removeAppAction)(['app' => $app->key]) }}
                                        </div>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if (count($entries) <= 1)
                <p class="io-muted" style="margin-top: .75rem;" data-no-apps>No other app yet. Run php artisan ops:pair on an app, then Add app here.</p>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
