<?php

declare(strict_types=1);

use LaravelAwsOps\GitHub\CurrentMode;
use LaravelAwsOps\GitHub\InfraModes;
use LaravelAwsOps\GitHub\WorkflowRun;

$sampleModes = static function (): InfraModes {
    return InfraModes::fromJson((string) json_encode([
        '_comment' => 'ignored',
        'normal' => [
            'label' => 'Normal',
            'description' => 'Small load.',
            'web_cpu' => 1024,
            'web_memory' => 2048,
            'ops_cpu' => 512,
            'aurora_min_acu' => 0.5,
            'aurora_reader' => false,
            'redis_node_type' => 'cache.t4g.small',
            'shiny_new_knob' => 3,
            'limits' => ['nat_gateway_count' => 1],
        ],
        'production' => [
            'label' => 'Production',
            'web_cpu' => 4096,
            'web_memory' => 8192,
            'ops_cpu' => 512,
            'aurora_min_acu' => 2,
            'aurora_reader' => false,
            'redis_node_type' => 'cache.r7g.large',
            'db_proxy' => true,
            'limits' => ['nat_gateway_count' => 1],
        ],
    ]));
};

it('reads every attribute of every mode generically, in file order, skipping comments', function () use ($sampleModes): void {
    $modes = $sampleModes();

    expect($modes->names())->toBe(['normal', 'production'])
        ->and($modes->attributes())->toBe(['web_cpu', 'web_memory', 'ops_cpu', 'aurora_min_acu', 'aurora_reader', 'redis_node_type', 'shiny_new_knob', 'limits.nat_gateway_count', 'db_proxy'])
        ->and($modes->label('normal'))->toBe('Normal')
        ->and($modes->modes['normal']['description'])->toBe('Small load.')
        ->and($modes->modes['production']['description'])->toBeNull();
});

it('labels known keys and humanises the rest', function () use ($sampleModes): void {
    $rows = collect($sampleModes()->rows())->keyBy('key');

    expect($rows['web_cpu']['label'])->toBe('Web task CPU')
        ->and($rows['aurora_min_acu']['label'])->toBe('Aurora min capacity')
        ->and($rows['db_proxy']['label'])->toBe('RDS Proxy')
        ->and($rows['shiny_new_knob']['label'])->toBe('Shiny new knob')
        ->and($rows['limits.nat_gateway_count']['label'])->toBe('Limits · NAT gateway count');
});

it('labels every attribute the scaffolded infra-modes.json defines', function (): void {
    $file = dirname(__DIR__, 2).'/examples/fresh-app/aws/terraform/infra-modes.json';
    $modes = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $keys = [];

    foreach ($modes as $name => $mode) {
        if (! is_array($mode) || str_starts_with((string) $name, '_') || str_starts_with((string) $name, '//')) {
            continue;
        }

        foreach (array_keys($mode) as $key) {
            if (! in_array($key, ['label', 'description'], true) && ! str_starts_with((string) $key, '_') && ! str_starts_with((string) $key, '//')) {
                $keys[] = $key;
            }
        }
    }

    expect($keys)->not->toBeEmpty();

    foreach (array_unique($keys) as $key) {
        expect(InfraModes::Labels)->toHaveKey($key);
    }
});

it('humanises an app-specific key it has no label for', function (): void {
    expect(InfraModes::labelFor('worker_cpu'))->toBe('Worker CPU')
        ->and(InfraModes::labelFor('api_queue_workers'))->toBe('API queue workers');
});

it('ships no app-specific labels', function (): void {
    // Only the scaffold's own roles and the shared AWS resources are labelled.
    $generic = '/^(web|ops|rds|aurora|redis|db|nat)_/';

    foreach (array_keys(InfraModes::Labels) as $key) {
        expect($key)->toMatch($generic)
            ->not->toStartWith('platform_')
            ->not->toStartWith('portal_');
    }
});

it('formats CPU units, memory, ACU and booleans', function () use ($sampleModes): void {
    $rows = collect($sampleModes()->rows())->keyBy('key');

    expect($rows['web_cpu']['values'])->toBe(['normal' => '1 vCPU', 'production' => '4 vCPU'])
        ->and($rows['ops_cpu']['values'])->toBe(['normal' => '0.5 vCPU', 'production' => '0.5 vCPU'])
        ->and($rows['web_memory']['values'])->toBe(['normal' => '2 GB', 'production' => '8 GB'])
        ->and($rows['aurora_min_acu']['values'])->toBe(['normal' => '0.5 ACU', 'production' => '2 ACU'])
        ->and($rows['aurora_reader']['values'])->toBe(['normal' => 'No', 'production' => 'No'])
        ->and($rows['db_proxy']['values'])->toBe(['normal' => '—', 'production' => 'Yes'])
        ->and($rows['redis_node_type']['values'])->toBe(['normal' => 'cache.t4g.small', 'production' => 'cache.r7g.large']);
});

it('marks the rows where the modes differ, a missing value included', function () use ($sampleModes): void {
    $differs = collect($sampleModes()->rows())->mapWithKeys(fn (array $row): array => [$row['key'] => $row['differs']])->all();

    expect($differs)->toBe([
        'web_cpu' => true,
        'web_memory' => true,
        'ops_cpu' => false,
        'aurora_min_acu' => true,
        'aurora_reader' => false,
        'redis_node_type' => true,
        'shiny_new_knob' => true,
        'limits.nat_gateway_count' => false,
        'db_proxy' => true,
    ]);
});

it('lists the changes from one mode to another', function () use ($sampleModes): void {
    $changes = collect($sampleModes()->changes('normal', 'production'))->keyBy('key');

    expect($changes->keys()->all())->toBe(['web_cpu', 'web_memory', 'aurora_min_acu', 'redis_node_type', 'shiny_new_knob', 'db_proxy'])
        ->and($changes['web_cpu'])->toMatchArray(['label' => 'Web task CPU', 'from' => '1 vCPU', 'to' => '4 vCPU'])
        ->and($changes['shiny_new_knob'])->toMatchArray(['from' => '3', 'to' => '—']);
});

it('refuses JSON that is not an object of modes', function (string $json): void {
    InfraModes::fromJson($json);
})->with([
    'not JSON' => '{nope',
    'a list' => '[1, 2]',
    'empty' => '{}',
    'a mode that is not an object' => '{"normal": 3}',
    'only comments' => '{"_comment": "x"}',
])->throws(InvalidArgumentException::class);

it('reads infra_mode and the overrides from mode.auto.tfvars', function (): void {
    $current = CurrentMode::fromTfvars(<<<'TFVARS'
        # Written by Actions → AWS infrastructure → Run workflow (mode). See infra-mode.tf.
        infra_mode = "production"

        // leaving production, step 1
        redis_queue_replicas = 1
        redis_queue_multi_az = false # until the second apply
        aurora_max_acu=48
        TFVARS);

    expect($current->mode)->toBe('production')
        ->and($current->hasOverrides())->toBeTrue()
        ->and($current->overrides)->toBe(['redis_queue_replicas' => '1', 'redis_queue_multi_az' => 'false', 'aurora_max_acu' => '48']);
});

it('reads a tfvars without overrides or without a mode', function (): void {
    expect(CurrentMode::fromTfvars("infra_mode = \"normal\"\n"))
        ->mode->toBe('normal')
        ->overrides->toBe([])
        ->and(CurrentMode::fromTfvars("# nothing yet\n")->mode)->toBeNull();
});

it('reads any tfvars text without throwing, unknown shapes simply ignored', function (): void {
    $current = CurrentMode::fromTfvars("{\"not\": \"tfvars\"}\n= orphan\ninfra_mode =\n\x00\xff");

    expect($current->mode)->toBeNull()
        ->and($current->overrides)->toBe([]);
});

it('reads a workflow run of unknown shape without throwing', function (): void {
    $run = WorkflowRun::fromApi(['id' => 'x', 'status' => ['odd'], 'triggering_actor' => 'nobody']);

    expect($run->status)->toBe('unknown')
        ->and($run->isInProgress())->toBeTrue()
        ->and($run->color())->toBe('warning')
        ->and($run->actor)->toBeNull()
        ->and($run->startedAt)->toBeNull()
        ->and($run->url)->toBeNull()
        ->and(WorkflowRun::fromApi(['status' => 'completed', 'conclusion' => 'failure'])->color())->toBe('danger');
});
