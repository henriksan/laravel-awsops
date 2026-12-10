<x-filament-panels::page>
    @include('ops::partials.styles')

    @php($notConfigured = $this->notConfigured())

    @if ($notConfigured !== null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured])
    @else
    <x-filament::section>
        <form wire:submit="run" class="io-row" style="align-items: flex-end;">
            <label>
                <span class="io-muted">Service</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model="service">
                        @foreach ($this->serviceOptions() as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label>
                <span class="io-muted">Query</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model="template">
                        @foreach (\LaravelAwsOps\Logs\QueryTemplate::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label>
                <span class="io-muted">Range</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model="range">
                        @foreach (\LaravelAwsOps\Logs\TimeRange::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label style="flex: 1 1 14rem;">
                <span class="io-muted">Contains (plain text)</span>
                <x-filament::input.wrapper :valid="! $errors->has('text')">
                    <x-filament::input type="text" wire:model="text" maxlength="{{ \LaravelAwsOps\Logs\LogQuery::MaxTextLength }}" />
                </x-filament::input.wrapper>
            </label>
            <label style="flex: 0 1 18rem;">
                <span class="io-muted">Task id (optional)</span>
                <x-filament::input.wrapper :valid="! $errors->has('task')">
                    <x-filament::input type="text" wire:model="task" />
                </x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit" wire:loading.attr="disabled">Run</x-filament::button>
        </form>
        @foreach (['service', 'template', 'range', 'text', 'task'] as $field)
            @error($field) <p style="color: rgb(220 38 38);">{{ $message }}</p> @enderror
        @endforeach
        <p class="io-muted" style="margin-top: .5rem;">At most {{ $this->maxRangeHours() }} hours back (a longer range is cut to that) and {{ \LaravelAwsOps\Logs\LogQuery::MaxRows }} lines. Secrets are masked. Every query is audited with its template and range, never the text.</p>
    </x-filament::section>

    @if ($outcome = $this->outcome())
        @if (! $outcome->isOk())
            @include('ops::partials.read-state', ['outcome' => $outcome])
        @else
            <x-filament::section>
                <x-slot name="heading">
                    <span class="io-row">
                        {{ count($outcome->data->lines) }} lines
                        <span class="io-muted">{{ $outcome->data->from->format('Y-m-d H:i') }} – {{ $outcome->data->to->format('H:i') }} UTC</span>
                        @unless ($outcome->data->isComplete())
                            <x-filament::badge color="warning">{{ $outcome->data->status }}: partial</x-filament::badge>
                        @endunless
                    </span>
                </x-slot>
                <div class="io-scroll">
                    <table class="io-table">
                        <thead><tr><th>Time (UTC)</th><th>Task</th><th>Message</th></tr></thead>
                        <tbody>
                            @forelse ($outcome->data->lines as $line)
                                <tr>
                                    <td class="io-mono" style="white-space: nowrap;">{{ $line->timestamp?->format('m-d H:i:s.v') }}</td>
                                    <td class="io-mono" title="{{ $line->logStream }}">{{ \Illuminate\Support\Str::limit($line->taskId(), 8, '') }}</td>
                                    <td class="io-mono io-log">{{ $line->message }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="io-muted">No lines.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @endif
    @endif
</x-filament-panels::page>
