<x-filament-panels::page>
    @include('ops::partials.styles')
    @include('ops::partials.apm-styles')

    <div class="io-stack" data-ops-app-state="apm">
        <a class="io-link io-muted" href="{{ $this->backUrl() }}">← All issues</a>

        @php($scope = $this->scope())
        @php($detail = $this->detail())

        @if (! $detail->isOk())
            @include('ops::partials.read-state', ['outcome' => $detail])
        @elseif ($detail->data === null)
            <x-filament::section>
                <p class="io-muted">{{ $scope->environment }} has no such issue.</p>
            </x-filament::section>
        @else
            @php($data = $detail->data)
            @php($issue = $data['issue'])

            <x-filament::section>
                <x-slot name="heading">
                    <span class="io-row">
                        <span class="io-mono">{{ $issue['class'] }}</span>
                        <x-filament::badge :color="match ($issue['status']) { 'open' => 'danger', 'resolved' => 'success', default => 'gray' }">{{ $issue['status'] }}</x-filament::badge>
                        @if ($issue['type'] === 'performance')
                            <x-filament::badge color="warning">{{ $issue['subtype'] ?? 'performance' }}</x-filament::badge>
                        @endif
                    </span>
                </x-slot>
                <p class="io-log">{{ $issue['message'] }}</p>
                <p class="io-muted" style="margin-top: .5rem;">
                    {{ number_format($issue['occurrences']) }} occurrences · first {{ substr($issue['first_seen'], 0, 16) }} · last {{ substr($issue['last_seen'], 0, 16) }} UTC
                </p>

                @if ($this->offersStatusChanges())
                    <div style="margin-top: 1rem;">
                        @if ($this->actionsUnlocked())
                            <div class="io-row">
                                @if ($issue['status'] !== 'resolved')
                                    <x-filament::button size="sm" color="success" wire:click="setStatus('resolved')">Resolve</x-filament::button>
                                @endif
                                @if ($issue['status'] !== 'ignored')
                                    <x-filament::button size="sm" color="gray" wire:click="setStatus('ignored')">Ignore</x-filament::button>
                                @endif
                                @if ($issue['status'] !== 'open')
                                    <x-filament::button size="sm" color="danger" wire:click="setStatus('open')">Reopen</x-filament::button>
                                @endif
                                <span class="io-muted">Resolved issues reopen when they recur; ignored ones stay ignored.</span>
                            </div>
                        @else
                            @include('ops::partials.step-up', ['message' => 'Changing the status needs a step-up:'])
                        @endif
                    </div>
                @endif
                @if ($message)
                    <p class="io-muted" style="margin-top: .5rem;">{{ $message }}</p>
                @endif
            </x-filament::section>

            @include('ops::partials.apm-scope', ['scope' => $scope])
            @include('ops::partials.apm-chart', ['heading' => 'Occurrences', 'type' => 'bar', 'chart' => $this->chart($scope, $data)])

            @if ($data['stack_trace'])
                <x-filament::section heading="Stack trace (latest occurrence)" collapsible>
                    <pre class="io-mono io-log" style="max-height: 28rem; overflow: auto;">{{ $data['stack_trace'] }}</pre>
                </x-filament::section>
            @endif

            <x-filament::section heading="Latest occurrences">
                @if ($data['occurrences'] === [])
                    <p class="io-muted">No single occurrences kept (NightOwl keeps them 14 days).</p>
                @else
                    <table class="io-table">
                        <thead><tr><th>At (UTC)</th><th>Where</th><th>Node</th><th>Handled</th></tr></thead>
                        <tbody>
                            @foreach ($data['occurrences'] as $occurrence)
                                <tr>
                                    <td class="io-mono">
                                        @if ($occurrence['trace'])
                                            <a class="io-link" href="{{ $this->timelineUrl($occurrence['trace']) }}">{{ substr($occurrence['at'], 0, 19) }}</a>
                                        @else
                                            {{ substr($occurrence['at'], 0, 19) }}
                                        @endif
                                    </td>
                                    <td class="io-mono io-muted">{{ $occurrence['file'] ?? '—' }}</td>
                                    <td class="io-mono io-muted">{{ $occurrence['server'] ?? '—' }}</td>
                                    <td>{{ $occurrence['handled'] ? 'yes' : 'no' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </x-filament::section>

            @if ($data['activity'] !== [])
                <x-filament::section heading="Activity">
                    <table class="io-table">
                        <tbody>
                            @foreach ($data['activity'] as $entry)
                                <tr>
                                    <td class="io-mono io-muted">{{ substr($entry['at'], 0, 16) }}</td>
                                    <td>{{ $entry['who'] }}</td>
                                    <td>{{ $entry['action'] === 'status_changed' ? ($entry['from'].' → '.$entry['to']) : $entry['action'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-filament::section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
