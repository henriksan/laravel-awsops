<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use LaravelAwsOps\Alarms\Alarm;
use LaravelAwsOps\Alarms\AlarmHistoryItem;
use LaravelAwsOps\Alarms\AlarmState;
use LaravelAwsOps\Console\CurrentApp;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The current app's CloudWatch alarms (names starting with one of its
 * alarm_prefixes) grouped by state, and their state changes over the last
 * 24 h. Reads after the first paint, then every 60 s, from a 30-second
 * cache per app (CloudWatchAlarms).
 */
class Alarms extends OpsPage
{
    use ScopedToApp;

    protected string $view = 'ops::pages.alarms';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $title = 'Alarms';

    protected static ?string $slug = 'alarms';

    protected static ?int $navigationSort = 12;

    public bool $loaded = false;

    public function load(): void
    {
        $this->loaded = true;
    }

    /** Why no app is shown, as a read outcome; null when one is. */
    public function notConfigured(): ?ReadOutcome
    {
        $problem = app(CurrentApp::class)->problem();

        return $problem === null ? null : ReadOutcome::unavailable($problem);
    }

    /**
     * @return ReadOutcome|null data: list<Alarm>; null until loaded or without an app
     */
    public function alarms(): ?ReadOutcome
    {
        return $this->loaded ? $this->reads()->alarms()?->cachedAlarms() : null;
    }

    /**
     * @param  list<Alarm>  $alarms
     * @return array<string, list<Alarm>> state value => its alarms, ALARM first; empty states left out
     */
    public function grouped(array $alarms): array
    {
        $groups = [];

        foreach ([AlarmState::Alarm, AlarmState::InsufficientData, AlarmState::Ok] as $state) {
            $inState = array_values(array_filter($alarms, fn (Alarm $alarm): bool => $alarm->state === $state));

            if ($inState !== []) {
                $groups[$state->value] = $inState;
            }
        }

        return $groups;
    }

    /**
     * @return ReadOutcome|null data: list<AlarmHistoryItem>; null until loaded or without an app
     */
    public function history(): ?ReadOutcome
    {
        return $this->loaded ? $this->reads()->alarms()?->cachedHistory() : null;
    }

    /** A link to the alarm in the CloudWatch console, in the app's region. */
    public function consoleUrl(string $alarmName): string
    {
        return $this->reads()->alarms()?->consoleUrl($alarmName) ?? '#';
    }

    /**
     * The current app's alarm name prefixes.
     *
     * @return list<string>
     */
    public function prefixes(): array
    {
        return app(CurrentApp::class)->app()->alarmPrefixes ?? [];
    }
}
