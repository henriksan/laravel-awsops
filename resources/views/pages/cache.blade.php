<x-filament-panels::page>
    @include('ops::partials.styles')

    <div class="io-stack">
    @php($appCache = $this->appCache())
    <div data-ops-app-state="cache">
        @if (! $appCache->isOk())
            @include('ops::partials.read-state', ['outcome' => $appCache])
        @else
            @php($cacheData = $appCache->data)
            <x-filament::section>
                <x-slot name="heading">Cache on {{ $this->appName() }}</x-slot>
                <x-slot name="description">Store <span class="io-mono">{{ $cacheData['store'] ?? '—' }}</span> · driver <span class="io-mono">{{ $cacheData['driver'] ?? '—' }}</span></x-slot>
                @if (is_array($cacheData['redis'] ?? null))
                    <table class="io-table">
                        <tbody>
                            @foreach (\LaravelAwsOps\Filament\Pages\Cache::AppCacheFields as $field => $label)
                                @if (array_key_exists($field, $cacheData['redis']))
                                    <tr><td>{{ $label }}</td><td class="io-mono">{{ is_int($cacheData['redis'][$field]) ? number_format($cacheData['redis'][$field]) : ($cacheData['redis'][$field] ?? '—') }}</td></tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="io-muted">Not a Redis store: no INFO fields or key count.</p>
                @endif
            </x-filament::section>
        @endif
    </div>

    @if ($this->canOperate())
        <x-filament::section heading="Forget one key">
            @if ($this->actionsUnlocked())
                <form wire:submit="forgetCacheKey" class="io-row">
                    <x-filament::input.wrapper>
                        <x-filament::input type="text" placeholder="Cache key" autocomplete="off" wire:model="forgetKey" />
                    </x-filament::input.wrapper>
                    <x-filament::button type="submit" color="danger">Forget</x-filament::button>
                </form>
                <p class="io-muted" style="margin-top: .5rem;">One key of the default store, without its cache prefix. Audited, for five minutes from your step-up.</p>
            @else
                @include('ops::partials.step-up', ['message' => 'Forgetting a cache key needs a step-up:'])
            @endif
        </x-filament::section>
    @endif

    @php($notConfigured = $this->notConfigured())

    @if ($notConfigured !== null)
        @include('ops::partials.read-state', ['outcome' => $notConfigured])
    @else
    <div wire:poll.30s class="io-stack">
        @forelse ($this->groups() as $key => $status)
            @php($group = $status['group'])
            @php($info = $status['info'])
            @php($memoryPercent = $info->isOk() ? $info->data['memory_percent'] : null)
            @php($cloudWatchMemory = $status['metrics']?->isOk() ? collect($status['metrics']->data)->firstWhere('spec.id', 'memory')?->latest : null)
            @php($highest = max($memoryPercent ?? 0, $cloudWatchMemory ?? 0))

            <div class="io-stack" data-valkey-group="{{ $key }}">
                @if ($highest > $status['warnPercent'])
                    <x-filament::section>
                        <div class="io-row">
                            <x-filament::badge color="danger">{{ $status['label'] }}: memory {{ $highest }} %</x-filament::badge>
                            <span>Above {{ $status['warnPercent'] }} %. With noeviction, writes fail when the cache is full, queues and locks included.</span>
                        </div>
                    </x-filament::section>
                @endif

                @if (! $group->isOk())
                    @include('ops::partials.read-state', ['outcome' => $group])
                @else
                    <x-filament::section>
                        <x-slot name="heading">
                            <span class="io-row">
                                {{ $status['label'] }}
                                <span class="io-mono io-muted">{{ $group->data->identifier }}</span>
                                <x-filament::badge :color="$group->data->status === 'available' ? 'success' : 'warning'">{{ $group->data->status }}</x-filament::badge>
                            </span>
                        </x-slot>
                        <p>{{ $group->data->engine }} · {{ $group->data->nodeType }} · failover {{ $group->data->automaticFailover ? 'on' : 'off' }} · multi-AZ {{ $group->data->multiAz ? 'on' : 'off' }}</p>
                        <table class="io-table" style="margin-top: .75rem;">
                            <thead><tr><th>Node</th><th>Role</th><th>AZ</th></tr></thead>
                            <tbody>
                                @foreach ($group->data->nodes as $node)
                                    <tr><td class="io-mono">{{ $node['id'] }}</td><td>{{ $node['role'] }}</td><td>{{ $node['az'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-filament::section>

                    @include('ops::partials.metrics', ['metrics' => $status['metrics']])
                @endif

                @if (! $info->isOk())
                    @include('ops::partials.read-state', ['outcome' => $info])
                @else
                    <x-filament::section :heading="$status['label'].': Redis INFO'">
                        <table class="io-table">
                            <tbody>
                                @foreach (\LaravelAwsOps\Filament\Pages\Cache::InfoFields as $field => $label)
                                    @if (array_key_exists($field, $info->data['info']))
                                        <tr><td>{{ $label }}</td><td class="io-mono">{{ $info->data['info'][$field] }}</td></tr>
                                    @endif
                                @endforeach
                                @if ($memoryPercent !== null)
                                    <tr><td>Memory used of max</td><td class="io-mono">{{ $memoryPercent }} %</td></tr>
                                @endif
                                <tr><td>Keys (DBSIZE)</td><td class="io-mono">{{ number_format($info->data['dbsize']) }}</td></tr>
                                @foreach ($info->data['info'] as $field => $value)
                                    @if (preg_match('/^db\d+$/', (string) $field))
                                        <tr><td>{{ $field }}</td><td class="io-mono">{{ is_array($value) ? http_build_query($value, '', ',') : $value }}</td></tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </x-filament::section>
                @endif
            </div>
        @empty
            <x-filament::section>
                <span class="io-muted">No Valkey group is configured for this app.</span>
            </x-filament::section>
        @endforelse
    </div>
    @endif
    </div>
</x-filament-panels::page>
