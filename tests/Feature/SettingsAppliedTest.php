<?php

declare(strict_types=1);

use LaravelAwsOps\Settings\OpsSettings;
use LaravelAwsOps\Settings\SettingsOverlay;
use LaravelAwsOps\Telemetry\QueueIngest;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;

// A value saved on the Settings page reaches what reads it: the agent's
// scope cap on its next request (ApplyOpsSettings), and telemetry's sample
// rates without rebuilding the ingest.

uses(InteractsWithAgent::class, InteractsWithTelemetry::class);

it('applies a new agent scope cap to the next agent request', function (): void {
    $this->bootAgent();

    $this->agentGet('v1/health')->assertOk();

    app(OpsSettings::class)->put(['ops.agent.scopes' => ['apm']]);

    $this->agentGet('v1/health')->assertForbidden();
});

it('samples telemetry at the new rate without rebuilding the ingest', function (): void {
    $this->bootTelemetry(['ops.telemetry.sampling.requests' => 1.0], nightwatch: false);
    $this->migrateSettingsTable();
    $ingest = app(QueueIngest::class);

    app(OpsSettings::class)->put(['ops.telemetry.sampling.requests' => 0.0]);
    SettingsOverlay::apply(app());

    $ingest->write($this->telemetryRecord('request'));
    $ingest->digest();

    expect($this->telemetryRows())->toHaveCount(0)
        ->and($this->counter(TelemetryCounter::SampledOut))->toBe(1)
        ->and(app(QueueIngest::class))->toBe($ingest);
});
