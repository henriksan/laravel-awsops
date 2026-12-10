<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Contracts\Operators;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Logs\LiveLogLine;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Logs\LiveTailCursor;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * The newest log lines of every node of the current app's chosen services,
 * merged by time, newest at the bottom (LiveTail). The page's script asks
 * fetchLines() every few seconds for the lines after the last one it has
 * and keeps the last LiveTail::MaxLines; the lines never sit in the
 * component's state, the cursor lives in the cache. Opening the page and
 * each start (a change of the services or the filter) are audited.
 */
class LiveLogs extends OpsPage
{
    use AuditsPageViews;
    use ScopedToApp;

    public const int RefreshMillis = 4_000;

    public const int CursorTtlSeconds = 600;

    public const string CursorCacheKey = 'ops:live-logs';

    protected string $view = 'ops::pages.live-logs';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-signal';

    protected static ?string $title = 'Live logs';

    protected static ?string $slug = 'live-logs';

    protected static ?int $navigationSort = 21;

    protected Width|string|null $maxContentWidth = Width::Full;

    /** @var list<string> */
    public array $services = [];

    public string $filter = '';

    #[Locked]
    public string $appliedFilter = '';

    #[Locked]
    public string $tailId = '';

    /** Bumped on every change of services or filter: the script then starts over. */
    #[Locked]
    public int $generation = 0;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewLiveLogs;
    }

    public function mount(): void
    {
        $this->services = array_keys($this->sources());
        $this->tailId = Str::random(32);
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    /**
     * @return array<string, string> key => label
     */
    public function sourceOptions(): array
    {
        return array_map(fn (array $source): string => $source['label'], $this->sources());
    }

    public function updatedServices(): void
    {
        $this->services = array_values(array_intersect(array_keys($this->sources()), $this->services));
        $this->restart();
    }

    public function applyFilter(): void
    {
        $this->validate(['filter' => ['nullable', 'string', 'max:'.LiveTail::MaxPatternLength]]);
        $this->appliedFilter = trim($this->filter);
        $this->restart();
    }

    /**
     * The lines since the previous call (all of the last minute on the
     * first), oldest first, with a notice per source that could not be read.
     *
     * @return array{generation: int, lines: list<array<string, mixed>>, notices: array<string, string>}
     */
    #[Renderless]
    public function fetchLines(): array
    {
        $this->validate([
            'services' => ['array'],
            'services.*' => [Rule::in(array_keys($this->sources()))],
            'appliedFilter' => ['nullable', 'string', 'max:'.LiveTail::MaxPatternLength],
        ]);

        $tail = $this->reads()->liveTail();

        if ($tail === null) {
            return ['generation' => $this->generation, 'lines' => [], 'notices' => []];
        }

        $key = $this->cursorKey();
        $batch = $tail->poll($this->services, $this->appliedFilter, LiveTailCursor::fromArray(self::cursorState(Cache::get($key))));
        Cache::put($key, $batch->cursor->toArray(), self::CursorTtlSeconds);

        return [
            'generation' => $this->generation,
            'lines' => array_map(fn (LiveLogLine $line): array => $line->toArray(), $batch->lines),
            'notices' => $batch->notices,
        ];
    }

    /**
     * The current app's sources (services with a log group); none without an app.
     *
     * @return array<string, array{label: string, log_group: string, stream_prefix: ?string}>
     */
    private function sources(): array
    {
        $app = app(CurrentApp::class)->app();

        return $app === null ? [] : LiveTail::sources($app);
    }

    private function restart(): void
    {
        Cache::forget($this->cursorKey());
        $this->generation++;

        app(AuditLog::class)->record(AuditAction::TailLogs, implode(',', $this->services), array_filter([
            'app' => app(CurrentApp::class)->id(),
            'services' => $this->services,
            'filter' => $this->appliedFilter === '' ? null : (new LogRedactor)->redact($this->appliedFilter),
        ], fn (mixed $value): bool => $value !== null));
    }

    private function cursorKey(): string
    {
        $operator = app(Operators::class)->current()?->getAuthIdentifier();

        return self::CursorCacheKey.':'.app(CurrentApp::class)->id().':'.(is_scalar($operator) ? (string) $operator : '').':'.$this->tailId;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function cursorState(mixed $cached): ?array
    {
        return is_array($cached) ? $cached : null;
    }
}
