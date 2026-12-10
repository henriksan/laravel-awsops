<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Fleet;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use LaravelAwsOps\Connections\FleetOverview;
use LaravelAwsOps\Filament\Pages\Fleet;
use LaravelAwsOps\Models\OpsApp;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * This console's own row on the Fleet page. Deferred and isolated (the
 * default of #[Defer]): the page renders its placeholder, and the browser
 * loads it in a request of its own, so a slow local dependency never holds
 * up the paired apps' rows. FleetOverview::localRow() starts no read once
 * ops.fleet.timeout has passed. Open alarms load afterwards (wire:init).
 * Writes no audit row: the Fleet page audits the view.
 */
#[Defer]
final class LocalFleetRow extends Component
{
    private const string Views = __DIR__.'/../../../resources/views/partials/';

    /** @var array<string, mixed> FleetRow::toArray() */
    #[Locked]
    public array $row = [];

    /** @var array{count: ?int, note: ?string}|null */
    #[Locked]
    public ?array $alarms = null;

    public function mount(): void
    {
        abort_unless(Fleet::canAccess(), 403);

        $this->row = app(FleetOverview::class)->localRow()->toArray();
    }

    public function loadAlarms(): void
    {
        abort_unless(Fleet::canAccess(), 403);

        $this->alarms = app(FleetOverview::class)->openAlarms([OpsApp::SelfKey])[OpsApp::SelfKey];
    }

    #[On('ops-fleet-refresh')]
    public function reload(): void
    {
        abort_unless(Fleet::canAccess(), 403);

        $this->row = app(FleetOverview::class)->localRow()->toArray();
        $this->alarms = null;
    }

    public function placeholder(): View
    {
        // A view, not a string: Livewire compiles a string as Blade.
        return app(ViewFactory::class)->file(self::Views.'fleet-row.blade.php', ['fleetRow' => app(FleetOverview::class)->selfEntry()->toArray(), 'fleetAlarms' => null]);
    }

    public function render(): View
    {
        return app(ViewFactory::class)->file(self::Views.'fleet-local-row.blade.php');
    }
}
