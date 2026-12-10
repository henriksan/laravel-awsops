<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Support\Enums\Width;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Connections\FleetOverview;
use LaravelAwsOps\Connections\FleetRow;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use Livewire\Attributes\Locked;

/**
 * One row per app: health, queue depth, failed jobs, error rate, last
 * deploy and open alarms.
 *
 * The first render calls no app and reads nothing locally: the paired
 * apps are registry rows showing "Loading…" and this console's row is the
 * placeholder of the deferred, isolated LocalFleetRow. Then load() reads
 * every paired app in one parallel round bounded by ops.fleet.timeout
 * (no retries) while LocalFleetRow loads in its own request; open alarms
 * follow from each app's AWS mapping. Running both at once needs a host
 * with more than one worker (PHP-FPM, Octane). Reading needs View; the
 * page view is audited, the loads are not.
 */
class Fleet extends OpsPage
{
    use AuditsPageViews;

    protected string $view = 'ops::pages.fleet';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $title = 'Fleet';

    protected static ?string $slug = 'fleet';

    protected static ?int $navigationSort = 96;

    protected Width|string|null $maxContentWidth = Width::Full;

    /** @var list<array<string, mixed>> the paired apps' FleetRow::toArray(), by key */
    #[Locked]
    public array $rows = [];

    public bool $loaded = false;

    public bool $alarmsLoaded = false;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewFleet;
    }

    public function mount(): void
    {
        $this->rows = self::arrays(app(FleetOverview::class)->remoteRows());
    }

    public function load(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->rows = self::arrays(app(FleetOverview::class)->loadRemote());
        $this->loaded = true;
        $this->alarmsLoaded = false;

        $this->js('$wire.loadAlarms()');
    }

    public function loadAlarms(): void
    {
        abort_unless(static::canAccess(), 403);

        $keys = array_values(array_filter(array_map(static fn (array $row): mixed => $row['key'] ?? null, $this->rows), 'is_string'));
        $alarms = app(FleetOverview::class)->openAlarms($keys);

        $this->rows = array_map(static function (array $row) use ($alarms): array {
            $alarm = $alarms[$row['key'] ?? ''] ?? null;

            return $alarm === null ? $row : [...$row, 'openAlarms' => $alarm['count'], 'alarmsNote' => $alarm['note']];
        }, $this->rows);
        $this->alarmsLoaded = true;
    }

    public function refresh(): void
    {
        $this->loaded = false;
        $this->alarmsLoaded = false;

        $this->load();
    }

    /**
     * @param  list<FleetRow>  $rows
     * @return list<array<string, mixed>>
     */
    private static function arrays(array $rows): array
    {
        return array_map(static fn (FleetRow $row): array => $row->toArray(), $rows);
    }
}
