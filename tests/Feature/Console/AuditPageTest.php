<?php

declare(strict_types=1);

use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Filament\Concerns\AuditsPageViews;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Component;
use Livewire\Livewire;

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
});

it('lists the audit rows on the Audit page, newest first', function (): void {
    $user = $this->actingAsVerifiedOperator();
    $audit = app(AuditLog::class);

    $this->travelTo(now()->subHours(2));
    $audit->record(AuditAction::ViewLogs, 'first-target', operator: $user);
    $this->travelBack();
    $this->travelTo(now()->subHour());
    $audit->record(AuditAction::ArtisanRun, 'second-target', status: AuditStatus::Refused, operator: $user);
    $this->travelBack();
    $audit->record(AuditAction::SecretSet, 'third-target', status: AuditStatus::Succeeded, operator: $user, stepUpMethod: 'passkey');

    $this->get('/ops/audit')
        ->assertOk()
        ->assertSeeInOrder(['third-target', 'second-target', 'first-target'])
        ->assertSee('Secret key set')
        ->assertSee('Artisan command')
        ->assertSee('Viewed logs')
        ->assertSee('Ada Operator')
        ->assertSee('passkey');
});

it('writes one audit row when a page using AuditsPageViews is opened, not on its updates', function (): void {
    $this->actingAsVerifiedOperator();

    // A named class: Livewire's finder reads the class name, and an anonymous one holds a NUL byte.
    $component = Livewire::test(AuditedPokePage::class);

    expect(AuditEntry::query()->where('action', AuditAction::ViewCache->value)->count())->toBe(1);

    $component->call('poke')->call('poke')->assertSet('pokes', 2);

    expect(AuditEntry::query()->where('action', AuditAction::ViewCache->value)->count())->toBe(1);
});

it('needs view', function (): void {
    $this->actingAsVerifiedOperator(['infra_ops.operate']);

    $this->get('/ops/audit')->assertForbidden();
});

final class AuditedPokePage extends Component
{
    use AuditsPageViews;

    public int $pokes = 0;

    protected static function viewAuditAction(): AuditAction
    {
        return AuditAction::ViewCache;
    }

    public function poke(): void
    {
        $this->pokes++;
    }

    public function render(): string
    {
        return '<div>pokes: {{ $pokes }}</div>';
    }
}
