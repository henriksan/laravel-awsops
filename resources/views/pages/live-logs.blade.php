<x-filament-panels::page>
    @include('ops::partials.styles')

    @once
        <script>
            /**
             * Live logs: asks the component for the lines after the last
             * one every few seconds, merges them by time and keeps the last
             * `max`. Starts over when the services or the filter change
             * (a new generation).
             */
            window.opsLiveLogs = function (wire, max, intervalMs) {
                return {
                    lines: [],
                    notices: {},
                    paused: false,
                    follow: true,
                    busy: false,
                    generation: null,
                    timer: null,
                    start() {
                        this.tick();
                        this.timer = setInterval(() => this.tick(), intervalMs);
                    },
                    destroy() {
                        clearInterval(this.timer);
                    },
                    toggle() {
                        this.paused = !this.paused;
                        if (!this.paused) {
                            this.tick();
                        }
                    },
                    async tick() {
                        if (this.paused || this.busy || document.hidden) {
                            return;
                        }
                        this.busy = true;
                        try {
                            const batch = await wire.fetchLines();
                            if (!batch) {
                                return;
                            }
                            if (batch.generation !== this.generation) {
                                this.lines = [];
                                this.generation = batch.generation;
                            }
                            this.notices = batch.notices || {};
                            if (batch.lines.length > 0) {
                                const merged = this.lines.concat(batch.lines);
                                merged.sort((a, b) => a.ts - b.ts || (a.id < b.id ? -1 : (a.id > b.id ? 1 : 0)));
                                this.lines = merged.slice(-max);
                                this.$nextTick(() => {
                                    const scroller = this.$refs.scroller;
                                    if (this.follow && scroller) {
                                        scroller.scrollTop = scroller.scrollHeight;
                                    }
                                });
                            }
                        } finally {
                            this.busy = false;
                        }
                    },
                };
            };
        </script>
    @endonce

    @php($notConfigured = $this->notConfigured())

    @if ($notConfigured !== null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured])
    @else
    <div class="io-stack" style="gap: 1rem;"
        x-data="opsLiveLogs($wire, {{ \LaravelAwsOps\Logs\LiveTail::MaxLines }}, {{ \LaravelAwsOps\Filament\Pages\LiveLogs::RefreshMillis }})"
        x-init="start()">
        <x-filament::section>
            <div class="io-row" style="justify-content: space-between; align-items: flex-end;">
                <div class="io-row" role="group" aria-label="Services">
                    @foreach ($this->sourceOptions() as $key => $label)
                        <label class="io-row" style="gap: .3rem;">
                            <x-filament::input.checkbox wire:model.live="services" value="{{ $key }}" />
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                <form wire:submit="applyFilter" class="io-row" style="flex: 1 1 18rem; justify-content: flex-end;">
                    <x-filament::input.wrapper :valid="! $errors->has('filter')" style="flex: 1 1 14rem; max-width: 28rem;">
                        <x-filament::input type="text" wire:model="filter" placeholder="Contains (exact text)" maxlength="{{ \LaravelAwsOps\Logs\LiveTail::MaxPatternLength }}" />
                    </x-filament::input.wrapper>
                    <x-filament::button type="submit" color="gray">Filter</x-filament::button>
                    <x-filament::button type="button" x-on:click="toggle()" x-bind:aria-pressed="paused ? 'true' : 'false'">
                        <span x-text="paused ? 'Resume' : 'Pause'">Pause</span>
                    </x-filament::button>
                </form>
            </div>
            @error('filter') <p style="color: rgb(220 38 38);">{{ $message }}</p> @enderror
            <p class="io-muted" style="margin-top: .5rem;">
                Every {{ \LaravelAwsOps\Filament\Pages\LiveLogs::RefreshMillis / 1000 }} s, the newest lines of all nodes, merged by time (UTC), newest at the bottom; the last {{ \LaravelAwsOps\Logs\LiveTail::MaxLines }} are kept.
                @if ($appliedFilter !== '')
                    Only lines containing <span class="io-mono">{{ $appliedFilter }}</span>.
                @endif
                Secrets are masked.
            </p>
        </x-filament::section>

        <div wire:ignore>
            <template x-for="(notice, key) in notices" :key="key">
                <p class="io-row" style="margin-bottom: .5rem;"><span class="io-muted" x-text="notice"></span></p>
            </template>

            <div class="io-row" style="justify-content: space-between; margin-bottom: .25rem;">
                <span class="io-muted">
                    <span x-text="lines.length"></span> lines
                    <span x-show="paused">· paused</span>
                </span>
                <label class="io-row io-muted" style="gap: .3rem;">
                    <input type="checkbox" x-model="follow"> Follow
                </label>
            </div>

            <div x-ref="scroller" class="io-scroll" style="height: calc(100dvh - 22rem); min-height: 20rem; overflow-y: auto; border: 1px solid rgba(127,127,127,.25); border-radius: .5rem;">
                <table class="io-table io-mono" style="font-size: .75rem;">
                    <tbody>
                        <template x-for="line in lines" :key="line.id">
                            <tr>
                                <td style="white-space: nowrap;" x-bind:title="line.at" x-text="line.time"></td>
                                <td style="white-space: nowrap;" x-text="line.label"></td>
                                <td style="white-space: nowrap;" x-bind:title="line.task" x-text="line.node"></td>
                                <td class="io-log" x-text="line.message"></td>
                            </tr>
                        </template>
                        <tr x-show="lines.length === 0"><td class="io-muted">Waiting for lines…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    @endif
</x-filament-panels::page>
