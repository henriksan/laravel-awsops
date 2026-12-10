<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/*
 * The agent needs no Filament, no Livewire and no AWS SDK. The first case
 * pretends they are absent in this process; the second proves it in a
 * separate process whose autoloader refuses to load them. Process is the
 * real facade here, never faked.
 */

/**
 * Run tests/Support/agent-without-console.php and decode what it printed.
 *
 * @return array<string, mixed>
 */
$runScript = static function (string ...$arguments): array {
    $result = Process::path(dirname(__DIR__, 3))
        ->timeout(60)
        ->run([PHP_BINARY, 'tests/Support/agent-without-console.php', ...$arguments]);

    expect($result->exitCode())->toBe(0, $result->errorOutput().$result->output());

    return json_decode(trim($result->output()), true, 512, JSON_THROW_ON_ERROR);
};

it('answers with Filament, Livewire and the AWS SDK pretended absent', function (): void {
    $this->pretendConsoleDependencies(filament: false, awsSdk: false);
    $this->bootAgent(config: ['queue.failed' => ['driver' => 'null']]);

    foreach (['health', 'queues', 'cache', 'database', 'schedule', 'horizon', 'app'] as $route) {
        $response = $this->agentGet("v1/{$route}");

        $response->assertOk();
        $this->assertAgentSigned($response);
        expect($response->json('state'))->not->toBe('unavailable', "{$route} is unavailable");
    }

    $apm = $this->agentGet('v1/apm/context');

    $apm->assertOk()->assertJsonPath('state', 'ok');
    $this->assertAgentSigned($apm);
});

it('answers in a process that cannot load Filament, Livewire or the AWS SDK', function () use ($runScript): void {
    $out = $runScript();

    expect($out['statuses'])->toBe([
        'health' => 200,
        'queues' => 200,
        'cache' => 200,
        'database' => 200,
        'schedule' => 200,
        'horizon' => 200,
        'app' => 200,
        'cache/forget' => 200,
        'pair' => 200,
        'pairing/unpair' => 200,
    ])->and($out['blocked'])->toBe([]);
});

it('blocks console classes in that process', function () use ($runScript): void {
    expect($runScript('control')['blocked'])->toContain('Filament\PanelProvider');
});
