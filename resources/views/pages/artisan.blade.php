<x-filament-panels::page>
    @include('ops::partials.styles')

    @if (! $this->isLocalApp())
        @php($remote = $this->remoteRun())
        @php($name = $this->appName())

        <div class="io-stack" @if ($this->remoteRunPending()) wire:poll.2s @endif>
            <x-filament::section>
                <x-slot name="heading">Run on {{ $name }}</x-slot>

                @unless ($this->isSteppedUp())
                    @include('ops::partials.step-up', ['message' => 'Running a command needs a step-up:'])
                @endunless

                <form wire:submit="run" class="io-row" style="margin-top: .75rem">
                    <span class="io-mono">php artisan</span>
                    <x-filament::input.wrapper style="flex: 1; min-width: 16rem">
                        <x-filament::input type="text" class="io-mono" placeholder="about" wire:model="commandLine" autocomplete="off" spellcheck="false" />
                    </x-filament::input.wrapper>
                    <x-filament::button type="submit" :disabled="! $this->isSteppedUp()">Run</x-filament::button>
                </form>
                @if ($error)
                    <p class="io-muted" style="color: var(--danger-600, #dc2626)">{{ $error }}</p>
                @endif
                <p class="io-muted">
                    {{ $name }} decides which commands it runs (its <span class="io-mono">ops.agent.artisan.allowed</span>).
                    It runs them on its own queue worker and audits each run; this console records the command name only.
                </p>
            </x-filament::section>

            @if ($remote)
                <x-filament::section>
                    @if ($remote->state === \LaravelAwsOps\Support\ReadState::Ok)
                        @php($runStatus = \LaravelAwsOps\Artisan\ArtisanRunStatus::tryFrom((string) ($remote->data['status'] ?? '')))
                        <x-slot name="heading">
                            <span class="io-row">
                                <span class="io-mono">php artisan {{ $remote->data['command'] ?? '' }}</span>
                                <x-filament::badge :color="$runStatus?->color() ?? 'gray'">{{ str_replace('_', ' ', (string) ($remote->data['status'] ?? '')) }}</x-filament::badge>
                                @if (($remote->data['exit_code'] ?? null) !== null)
                                    <span class="io-muted">exit {{ $remote->data['exit_code'] }}</span>
                                @endif
                            </span>
                        </x-slot>
                        <pre class="io-mono" style="white-space: pre-wrap; word-break: break-all; max-height: 60vh; overflow: auto; margin: 0">{{ ($remote->data['output'] ?? '') ?: ($runStatus?->isFinal() ? '(no output)' : 'Waiting for output…') }}</pre>
                    @else
                        <x-slot name="heading">Run {{ $this->selectedRunId }}</x-slot>
                        <p class="io-muted">{{ $remote->message }}</p>
                    @endif
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">Runs on {{ $name }} this session</x-slot>
                @forelse ($this->remoteRunIds as $runId)
                    <x-filament::button size="xs" :color="$runId === $this->selectedRunId ? 'primary' : 'gray'" wire:click="select({{ $runId }})">Run {{ $runId }}</x-filament::button>
                @empty
                    <p class="io-muted">No commands run on {{ $name }} from this page yet.</p>
                @endforelse
            </x-filament::section>
        </div>
    @else
        @php($selected = $this->selectedRun())


        <div class="io-stack" @if ($selected && ! $selected->isFinished()) wire:poll.2s @endif>
            <x-filament::section>
                <x-slot name="heading">Run a command</x-slot>

                @unless ($this->isSteppedUp())
                    @include('ops::partials.step-up', ['message' => 'Running a command needs a step-up:'])
                @endunless

                <form wire:submit="run" class="io-row" style="margin-top: .75rem">
                    <span class="io-mono">php artisan</span>
                    <x-filament::input.wrapper style="flex: 1; min-width: 16rem">
                        <x-filament::input type="text" class="io-mono" placeholder="migrate:status" wire:model="commandLine" autocomplete="off" spellcheck="false" />
                    </x-filament::input.wrapper>
                    <x-filament::button type="submit" :disabled="! $this->isSteppedUp()">Run</x-filament::button>
                </form>
                @if ($error)
                    <p class="io-muted" style="color: var(--danger-600, #dc2626)">{{ $error }}</p>
                @endif
                <p class="io-muted">
                    Allowed: <span class="io-mono">{{ implode(', ', $this->allowedCommands()) ?: 'none' }}</span>
                    (ops.console.artisan.allowed). Runs on a queue worker, one process per command, at most
                    {{ \LaravelAwsOps\Artisan\RunArtisanCommand::MaxSeconds }} s. Commands that wipe or roll back data, change the
                    app key, take the app down, wait for input or run forever are refused even when allowed. Every run is audited.
                </p>
            </x-filament::section>

            @if ($selected)
                <x-filament::section>
                    <x-slot name="heading">
                        <span class="io-row">
                            <span class="io-mono">php artisan {{ $selected->command_line }}</span>
                            <x-filament::badge :color="$selected->status->color()">{{ str_replace('_', ' ', $selected->status->value) }}</x-filament::badge>
                            @if ($selected->exit_code !== null)
                                <span class="io-muted">exit {{ $selected->exit_code }}</span>
                            @endif
                            @unless ($selected->isFinished())
                                <x-filament::button size="xs" color="gray" wire:click="cancel({{ $selected->id }})">Cancel</x-filament::button>
                            @endunless
                        </span>
                    </x-slot>
                    <pre class="io-mono" style="white-space: pre-wrap; word-break: break-all; max-height: 60vh; overflow: auto; margin: 0">{{ $selected->output ?: ($selected->isFinished() ? '(no output)' : 'Waiting for output…') }}</pre>
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">Recent runs</x-slot>
                <div class="io-scroll">
                    <table class="io-table">
                        <thead><tr><th>Started</th><th>Command</th><th>By</th><th>Status</th><th>Duration</th></tr></thead>
                        <tbody>
                            @forelse ($this->runs() as $run)
                                <tr wire:click="select({{ $run->id }})" style="cursor: pointer">
                                    <td>{{ $run->created_at?->format('Y-m-d H:i:s') }}</td>
                                    <td class="io-mono">{{ \Illuminate\Support\Str::limit($run->command_line, 80) }}</td>
                                    <td>{{ $run->user_email }}</td>
                                    <td><x-filament::badge :color="$run->status->color()">{{ str_replace('_', ' ', $run->status->value) }}</x-filament::badge></td>
                                    <td>{{ $run->started_at && $run->finished_at ? $run->started_at->diffInSeconds($run->finished_at, true).' s' : '' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="io-muted">No commands run yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        </div>
    @endif
</x-filament-panels::page>
