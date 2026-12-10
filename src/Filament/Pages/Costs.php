<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\RateLimiter;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Costs\CostExplorer;
use LaravelAwsOps\Costs\CostSnapshot;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The current app's AWS bill of the month, like the Cost Explorer console:
 * month to date, the month's forecast and last month as figures, and per
 * service the month to date, a linear estimate of the month, last month and
 * the change. Needs the View and the Costs permission.
 *
 * Every Cost Explorer request is billed, so the page reads through the
 * cache (MonthlyCosts, CostExplorer; six hours by default) and never asks
 * AWS on a render whose queries are cached. Refresh reads all four queries
 * again, at most once per ops.costs.refresh_minutes per app for everyone.
 * A refresh is a read, not a write.
 */
class Costs extends OpsPage
{
    use ScopedToApp;

    public const string RefreshLimiterKey = 'ops:costs-refresh';

    /** Bars of the daily chart. */
    public const string ChartColor = '#2563eb';

    protected string $view = 'ops::pages.costs';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?string $title = 'Costs';

    protected static ?string $slug = 'costs';

    protected static ?int $navigationSort = 35;

    /** This request's snapshot (each render reads the cache once). */
    protected ?CostSnapshot $costSnapshot = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && ConsolePermission::Costs->grantedTo();
    }

    /**
     * Why no costs are shown, as a read outcome; null when they are. A
     * paired app without cost allocation tags reads nothing: an unfiltered
     * query would show the whole account's bill as that one app's.
     */
    public function notConfigured(): ?ReadOutcome
    {
        $current = app(CurrentApp::class);
        $problem = $current->problem();

        if ($problem !== null) {
            return ReadOutcome::unavailable($problem);
        }

        if (! $current->isSelf() && ($current->app()->costTags ?? []) === []) {
            $key = $this->app;

            return ReadOutcome::unavailable("No cost allocation tags for {$key} (ops.aws.apps.{$key}.cost_filters): the console never shows the whole account's costs as one app's.");
        }

        return null;
    }

    /** The month's costs from the cache; null without an app or its cost tags. */
    public function snapshot(): ?CostSnapshot
    {
        if ($this->costSnapshot === null && $this->notConfigured() !== null) {
            return null;
        }

        return $this->costSnapshot ??= $this->reads()->costs()?->read(CarbonImmutable::now('UTC'));
    }

    /**
     * Reads every query from Cost Explorer again, unless anyone refreshed
     * this app's costs in the last refresh_minutes.
     */
    public function refreshCosts(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->notConfigured() !== null) {
            return;
        }

        $costs = $this->reads()->costs();
        $appId = app(CurrentApp::class)->id();

        if ($costs === null || $appId === null) {
            return;
        }

        $key = self::RefreshLimiterKey.':'.$appId;

        $refreshed = RateLimiter::attempt($key, 1, function () use ($costs): void {
            $this->costSnapshot = $costs->read(CarbonImmutable::now('UTC'), fresh: true);
        }, CostExplorer::refreshSeconds());

        if (! $refreshed) {
            Notification::make()
                ->title('Refreshed recently')
                ->body('Cost Explorer bills every request, so the costs are refreshed at most once every '.self::refreshMinutes().' minutes. Try again in '.CarbonImmutable::now()->addSeconds(RateLimiter::availableIn($key))->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE).'.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()->title('Refreshed')->body('Read from Cost Explorer just now.')->success()->send();
    }

    public static function refreshMinutes(): int
    {
        return intdiv(CostExplorer::refreshSeconds(), 60);
    }

    public static function cacheHours(): int
    {
        return intdiv(CostExplorer::cacheSeconds(), 3600);
    }

    /**
     * The daily chart in Chart.js form; null without daily totals. The
     * amounts go out as two-decimal strings (Chart.js parses them).
     *
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>}|null
     */
    public function dailyChart(): ?array
    {
        $days = $this->snapshot()?->dailyTotals();

        if ($days === null) {
            return null;
        }

        return [
            'labels' => array_map(fn (string $day): string => CarbonImmutable::parse($day)->format('M j'), array_keys($days)),
            'datasets' => [[
                'label' => 'Cost (USD)',
                'data' => array_map(fn (string $amount): string => (string) BigDecimal::of($amount)->toScale(2, RoundingMode::HalfUp), array_values($days)),
                'backgroundColor' => self::ChartColor,
                'borderColor' => self::ChartColor,
            ]],
        ];
    }
}
