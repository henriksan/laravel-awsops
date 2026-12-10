<?php

declare(strict_types=1);

use Aws\ApplicationAutoScaling\ApplicationAutoScalingClient;
use Aws\CloudWatch\CloudWatchClient;
use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\CostExplorer\CostExplorerClient;
use Aws\Ecs\EcsClient;
use Aws\ElastiCache\ElastiCacheClient;
use Aws\Rds\RdsClient;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\GitHub\CurrentMode;
use LaravelAwsOps\GitHub\InfraModes;
use LaravelAwsOps\Tests\Support\PackageFiles;
use LaravelAwsOps\Tests\Support\TerraformFiles;

/** The 15 attributes every shipped mode carries, in file order. */
$attributes = [
    'web_cpu', 'web_memory', 'web_min_tasks', 'web_max_tasks', 'ops_cpu', 'ops_memory',
    'aurora_min_acu', 'aurora_max_acu', 'aurora_reader', 'rds_instance_class', 'rds_multi_az',
    'redis_node_type', 'redis_replicas', 'redis_queue_node_type', 'redis_queue_replicas',
];

/** Whether (cpu, memory) is a task size Fargate accepts. */
$fargateSizeIsValid = static function (int $cpu, int $memory): bool {
    $memories = match ($cpu) {
        256 => [512, 1024, 2048],
        512 => range(1024, 4096, 1024),
        1024 => range(2048, 8192, 1024),
        2048 => range(4096, 16384, 1024),
        4096 => range(8192, 30720, 1024),
        8192 => range(16384, 61440, 4096),
        16384 => range(32768, 122880, 8192),
        default => [],
    };

    return in_array($memory, $memories, true);
};

it('ships the five infra modes the console reads, in order', function (): void {
    $modes = InfraModes::fromJson((string) file_get_contents(TerraformFiles::moduleDir().'/infra-modes.json'));

    expect($modes->names())->toBe(['minimal', 'normal', 'baseline', 'production', 'max']);

    foreach ($modes->names() as $name) {
        expect(trim($modes->label($name)))->not->toBe('')
            ->and(TerraformFiles::infraModes()[$name]['label'] ?? null)->toBeString()->not->toBe('');
    }
});

it('gives every mode the same attributes', function () use ($attributes): void {
    foreach (TerraformFiles::infraModes() as $name => $mode) {
        expect(array_slice(array_keys($mode), 0, 2))->toBe(['label', 'description'], "mode {$name}")
            ->and(array_values(array_diff(array_keys($mode), ['label', 'description'])))
            ->toBe($attributes, "mode {$name}");
    }
});

it('uses every mode attribute in the module', function () use ($attributes): void {
    $source = TerraformFiles::moduleSource();

    expect($source)->not->toBe('');

    foreach ($attributes as $key) {
        expect($source)->toContain("local.mode.{$key}");
    }
});

it('renders every attribute for every mode', function () use ($attributes): void {
    $rows = InfraModes::fromJson((string) file_get_contents(TerraformFiles::moduleDir().'/infra-modes.json'))->rows();

    expect(array_column($rows, 'key'))->toBe($attributes);

    foreach ($rows as $row) {
        expect($row['values'])->toHaveCount(5)
            ->and(array_filter($row['values'], static fn (string $value): bool => $value === '—'))->toBe([], $row['key']);
    }
});

it('sizes every web and ops task as a valid Fargate pair', function () use ($fargateSizeIsValid): void {
    expect($fargateSizeIsValid(512, 8192))->toBeFalse()
        ->and($fargateSizeIsValid(512, 1024))->toBeTrue();

    foreach (TerraformFiles::infraModes() as $name => $mode) {
        foreach (['web', 'ops'] as $prefix) {
            $cpu = $mode["{$prefix}_cpu"];
            $memory = $mode["{$prefix}_memory"];

            expect($cpu)->toBeInt()
                ->and($memory)->toBeInt()
                ->and($fargateSizeIsValid($cpu, $memory))->toBeTrue("{$name} {$prefix}: {$cpu} CPU / {$memory} MiB");
        }
    }
});

it("keeps every mode's bounds ordered", function (): void {
    foreach (TerraformFiles::infraModes() as $name => $mode) {
        expect($mode['web_min_tasks'])->toBeInt()->toBeGreaterThanOrEqual(1, $name)
            ->and($mode['web_max_tasks'])->toBeInt()->toBeGreaterThanOrEqual($mode['web_min_tasks'], $name);

        $min = (float) $mode['aurora_min_acu'];
        $max = (float) $mode['aurora_max_acu'];

        expect($min)->toBeGreaterThanOrEqual(0.0, $name)
            ->and($max)->toBeGreaterThanOrEqual($min, $name)
            ->and($max)->toBeLessThanOrEqual(256.0, $name)
            ->and(fmod($min * 2, 1.0))->toBe(0.0, "{$name} aurora_min_acu step")
            ->and(fmod($max * 2, 1.0))->toBe(0.0, "{$name} aurora_max_acu step");

        foreach (['redis_replicas', 'redis_queue_replicas'] as $key) {
            expect($mode[$key])->toBeInt()->toBeGreaterThanOrEqual(0, "{$name} {$key}")->toBeLessThanOrEqual(5, "{$name} {$key}");
        }

        foreach (['aurora_reader', 'rds_multi_az'] as $key) {
            expect($mode[$key])->toBeBool("{$name} {$key}");
        }
    }
});

it('finds blocks, declarations and action lists in HCL', function (): void {
    $hcl = <<<'HCL'
        resource "aws_eip" "nat" {
          domain = "vpc"
          tags   = { Name = "${var.name}-nat}" }
          lifecycle {
            prevent_destroy = true
          }
        }

        resource "aws_eip" "spare" {
          domain = "${var.kind == "x" ? "vpc" : "}"}"
        }

        data "aws_iam_role" "existing" {
          name = "a-role"
        }

        locals {
          policy = jsonencode({
            Statement = [
              { Effect = "Allow", Action = ["ecs:DescribeServices", "logs:GetLogEvents"], Resource = "*" },
              { Effect = "Allow", Action = [
                "sts:AssumeRole",
              ], Resource = "arn:${local.partition}:iam::role/x" },
            ]
          })
        }
        HCL;

    expect(TerraformFiles::block($hcl, 'resource "aws_eip" "nat"'))->toBe(<<<'HCL'
        resource "aws_eip" "nat" {
          domain = "vpc"
          tags   = { Name = "${var.name}-nat}" }
          lifecycle {
            prevent_destroy = true
          }
        }
        HCL)
        ->and(TerraformFiles::block($hcl, 'resource "aws_eip" "spare"'))->toBe(<<<'HCL'
        resource "aws_eip" "spare" {
          domain = "${var.kind == "x" ? "vpc" : "}"}"
        }
        HCL)
        ->and(TerraformFiles::block($hcl, 'resource "aws_eip" "missing"'))->toBeNull()
        ->and(TerraformFiles::declarations($hcl, 'resource', 'aws_eip'))->toBe(['nat', 'spare'])
        ->and(TerraformFiles::declarations($hcl, 'data', 'aws_iam_role'))->toBe(['existing'])
        ->and(TerraformFiles::declarations($hcl, 'resource', 'aws_iam_role'))->toBe([])
        ->and(TerraformFiles::actionLists($hcl))->toBe(['ecs:DescribeServices', 'logs:GetLogEvents', 'sts:AssumeRole']);
});

/** The right-hand side of a one-line `<name> = …` local in network.tf, whitespace-normalised. */
$networkLocal = static function (string $name): string {
    $found = preg_match('/^[ \t]*'.preg_quote($name, '/').'[ \t]*=[ \t]*(.+)$/m', TerraformFiles::file('network.tf'), $match);

    expect($found)->toBe(1, "local {$name} in network.tf");

    return (string) preg_replace('/\s+/', ' ', trim($match[1]));
};

/** The `count = …` line of a block, whitespace-normalised; null without one. */
$countLine = static function (string $block): ?string {
    return preg_match('/^[ \t]*count[ \t]*=[ \t]*(.+)$/m', $block, $match) === 1
        ? 'count = '.preg_replace('/\s+/', ' ', trim($match[1]))
        : null;
};

it('allows exactly one NAT gateway', function () use ($countLine): void {
    $source = TerraformFiles::moduleSource();

    expect(TerraformFiles::declarations($source, 'resource', 'aws_nat_gateway'))->toBe(['main']);

    $nat = (string) TerraformFiles::block($source, 'resource "aws_nat_gateway" "main"');

    expect($countLine($nat))->toBe('count = local.create_vpc ? 1 : 0')
        ->and($nat)->not->toContain('secondary_allocation_ids')
        ->and($nat)->not->toContain('secondary_private_ip_address_count')
        ->and($source)->not->toContain('nat_gateway_count')
        ->and((string) file_get_contents(TerraformFiles::moduleDir().'/infra-modes.json'))->not->toContain('nat_gateway_count');
});

it('keeps the egress IP', function () use ($countLine): void {
    $source = TerraformFiles::moduleSource();
    $eip = (string) TerraformFiles::block($source, 'resource "aws_eip" "nat"');
    $nat = (string) TerraformFiles::block($source, 'resource "aws_nat_gateway" "main"');

    expect(preg_replace('/\s+/', ' ', $eip))->toContain('prevent_destroy = true')
        ->and($countLine($eip))->not->toBeNull()
        ->and($countLine($eip))->toBe($countLine($nat));
});

it("verifies an existing VPC's NAT instead of trusting it", function (): void {
    $source = TerraformFiles::moduleSource();
    $variable = (string) TerraformFiles::block($source, 'variable "existing_vpc"');

    expect($variable)->toContain('nat_gateway_id')
        ->and($variable)->not->toContain('egress_ip');

    preg_match_all('/^[ \t]*variable\s+"([^"]+)"/m', $source, $variables);

    foreach ($variables[1] as $name) {
        expect($name)->not->toContain('egress')
            ->and($name)->not->toContain('public_ip');
    }

    $nat = TerraformFiles::block($source, 'data "aws_nat_gateway" "existing"');

    expect($nat)->not->toBeNull()
        ->and($nat)->toContain('postcondition')
        ->and($nat)->toContain('var.existing_vpc.vpc_id')
        ->and($nat)->toContain('"available"')
        ->and($nat)->toContain('"public"')
        ->and($nat)->toContain('secondary_allocation_ids')
        ->and($nat)->toContain('availability_mode')
        ->and($nat)->toContain('"zonal"')
        ->and($nat)->toContain('regional_nat_gateway_address');

    $routes = TerraformFiles::block($source, 'data "aws_route_table" "existing_app"');

    expect($routes)->not->toBeNull();
    expect(preg_match('/^[ \t]*for_each[ \t]*=.*existing_vpc\.private_subnet_ids/m', (string) $routes))->toBe(1);
    expect($routes)->toContain('postcondition')
        ->and($routes)->toContain('"0.0.0.0/0"')
        ->and($routes)->toContain('nat_gateway_id')
        ->and($routes)->toContain('"::/0"');
});

it('derives the static egress IP from the NAT', function () use ($networkLocal): void {
    $source = TerraformFiles::moduleSource();
    $output = (string) TerraformFiles::block($source, 'output "nat_public_ip"');

    expect($output)->not->toBe('')
        ->and($output)->not->toContain('var.');

    $egress = $networkLocal('egress_ip');

    expect($egress)->toContain('aws_eip.nat')
        ->and($egress)->toContain('data.aws_nat_gateway.existing')
        ->and(TerraformFiles::block($source, 'output "nat_gateway_ids"'))->toContain('precondition');
});

it('runs tasks only in the verified subnets', function () use ($networkLocal): void {
    $found = preg_match('/^local\.create_vpc \? aws_subnet\.app\[\*\]\.id : (.+)$/', $networkLocal('app_subnet_ids'), $match);

    expect($found)->toBe(1)
        ->and($match[1])->toBe('var.existing_vpc.private_subnet_ids');

    $routes = (string) TerraformFiles::block(TerraformFiles::moduleSource(), 'data "aws_route_table" "existing_app"');

    expect($routes)->toContain('for_each = toset(try(var.existing_vpc.private_subnet_ids, []))');
});

it('never lets Terraform wipe the database', function (): void {
    $source = TerraformFiles::moduleSource();

    foreach (['resource "aws_rds_cluster" "this"', 'resource "aws_db_instance" "this"'] as $header) {
        $block = TerraformFiles::block($source, $header);

        expect($block)->not->toBeNull($header);

        $normalised = (string) preg_replace('/\s+/', ' ', (string) $block);

        expect($normalised)->toContain('deletion_protection = true')
            ->and($normalised)->toContain('skip_final_snapshot = false')
            ->and($normalised)->toContain('storage_encrypted = true')
            ->and($normalised)->toContain('prevent_destroy = true')
            ->and($normalised)->not->toContain('apply_immediately');
    }

    expect(preg_replace('/\s+/', ' ', TerraformFiles::file('database.tf')))->not->toContain('publicly_accessible = true');
});

it('never puts a secret value in Terraform', function (): void {
    $source = TerraformFiles::moduleSource();

    expect($source)->not->toBe('');

    foreach (['aws_secretsmanager_secret_version', 'secret_string', 'master_password', 'auth_token'] as $forbidden) {
        expect($source)->not->toContain($forbidden);
    }
});

it('keeps every bucket private', function (): void {
    $source = TerraformFiles::moduleSource();
    $block = TerraformFiles::block($source, 'resource "aws_s3_bucket_public_access_block" "this"');

    expect($block)->not->toBeNull();

    $normalised = (string) preg_replace('/\s+/', ' ', (string) $block);

    foreach (['block_public_acls', 'block_public_policy', 'ignore_public_acls', 'restrict_public_buckets'] as $flag) {
        expect($normalised)->toContain("{$flag} = true");
    }

    expect($source)->not->toContain('aws_s3_bucket_acl')
        ->and($source)->not->toContain('"public-read');
});

it('grants the console read role exactly the read layer\'s operations', function (): void {
    $prefixes = [
        EcsClient::class => 'ecs',
        ApplicationAutoScalingClient::class => 'application-autoscaling',
        CloudWatchLogsClient::class => 'logs',
        CloudWatchClient::class => 'cloudwatch',
        RdsClient::class => 'rds',
        ElastiCacheClient::class => 'elasticache',
        CostExplorerClient::class => 'ce',
    ];

    $keys = array_keys(AwsAppClients::ReadOperations);
    $mapped = array_keys($prefixes);
    sort($keys);
    sort($mapped);

    expect($mapped)->toBe($keys);

    $expected = ['sts:AssumeRole'];

    foreach (AwsAppClients::ReadOperations as $client => $operations) {
        foreach ($operations as $operation) {
            $expected[] = $prefixes[$client].':'.$operation;
        }
    }

    $granted = array_values(array_unique(TerraformFiles::actionLists(TerraformFiles::file('console-read.tf'))));
    $expected = array_values(array_unique($expected));
    sort($granted);
    sort($expected);

    expect($granted)->toBe($expected);
});

it('never grants the console task definitions, secrets, parameters or PassRole', function (): void {
    $source = TerraformFiles::file('console-read.tf');

    expect($source)->not->toBe('');

    foreach (['DescribeTaskDefinition', 'secretsmanager:', 'ssm:', 'kms:', 'iam:PassRole', '"*:*"', 'ExternalId'] as $forbidden) {
        expect($source)->not->toContain($forbidden);
    }
});

it('keeps the web task role free of console reads', function (): void {
    $block = TerraformFiles::block(TerraformFiles::moduleSource(), 'resource "aws_iam_role_policy" "web_task"');

    expect($block)->not->toBeNull();

    foreach (['console_read', 'ecs:', 'logs:', 'ce:', 'cloudwatch:'] as $forbidden) {
        expect((string) $block)->not->toContain($forbidden);
    }
});

it('never runs two ops tasks', function (): void {
    $block = TerraformFiles::block(TerraformFiles::moduleSource(), 'resource "aws_ecs_service" "ops"');

    expect($block)->not->toBeNull();

    $normalised = (string) preg_replace('/\s+/', ' ', (string) $block);

    expect($normalised)->toContain('desired_count = 1')
        ->and($normalised)->toContain('deployment_minimum_healthy_percent = 0')
        ->and($normalised)->toContain('deployment_maximum_percent = 100')
        ->and($normalised)->not->toContain('aws_appautoscaling');
});

it("keeps the accelerator's static IPs", function (): void {
    $block = TerraformFiles::block(TerraformFiles::moduleSource(), 'resource "aws_globalaccelerator_accelerator" "this"');

    expect($block)->not->toBeNull();

    $normalised = (string) preg_replace('/\s+/', ' ', (string) $block);

    expect($normalised)->toContain('prevent_destroy = true')
        ->and($normalised)->toContain('provider = aws.us_west_2');
});

it('never gives a task a public IP', function (): void {
    $ecs = TerraformFiles::file('ecs.tf');

    preg_match_all('/^[ \t]*assign_public_ip\b.*$/m', $ecs, $lines);

    expect($lines[0])->toHaveCount(2);

    foreach ($lines[0] as $line) {
        expect(preg_replace('/\s+/', ' ', trim($line)))->toBe('assign_public_ip = false');
    }

    foreach (['web', 'ops'] as $service) {
        $block = (string) TerraformFiles::block($ecs, "resource \"aws_ecs_service\" \"{$service}\"");

        expect(preg_match('/^[ \t]*subnets[ \t]*=[ \t]*local\.app_subnet_ids[ \t]*$/m', $block))->toBe(1, $service);
    }
});

it('documents every input and output', function (): void {
    $readme = (string) file_get_contents(TerraformFiles::moduleDir().'/README.md');
    $source = TerraformFiles::moduleSource();

    $names = [];

    foreach (['variable', 'output'] as $kind) {
        preg_match_all('/^'.$kind.'\s+"([^"]+)"\s*\{/m', $source, $matches);

        expect($matches[1])->not->toBe([], $kind);

        foreach ($matches[1] as $name) {
            $names[] = $name;
            $block = (string) TerraformFiles::block($source, "{$kind} \"{$name}\"");

            expect(preg_match('/^[ \t]*description[ \t]*=/m', $block))->toBe(1, "{$kind} {$name} has a description");
        }
    }

    foreach ($names as $name) {
        expect($readme)->toContain("`{$name}`");
    }
});

it("names every alarm with the console's prefix", function (): void {
    $alarm = (string) TerraformFiles::block(TerraformFiles::file('alarms.tf'), 'resource "aws_cloudwatch_metric_alarm" "this"');

    expect($alarm)->not->toBe('')
        ->and(preg_match('/^[ \t]*alarm_name[ \t]*=[ \t]*"\$\{local\.alarm_prefix\}\$\{each\.key\}"[ \t]*$/m', $alarm))->toBe(1)
        ->and(preg_match('/^[ \t]*alarm_prefix[ \t]*=[ \t]*"\$\{var\.name\}-ops-"[ \t]*$/m', TerraformFiles::file('main.tf')))->toBe(1);
});

it('reads the security posture from the resources', function (): void {
    $posture = (string) TerraformFiles::block(TerraformFiles::file('posture.tf'), 'output "security_posture"');

    expect($posture)->not->toBe('')
        ->and(preg_match('/=\s*(true|false)\b/', $posture))->toBe(0);

    foreach ([
        'aws_nat_gateway.main', 'aws_eip.nat', 'aws_route.app_nat', 'data.aws_route_table.existing_app',
        'aws_s3_bucket_public_access_block.this', 'aws_s3_bucket_ownership_controls.this',
        'aws_s3_bucket_server_side_encryption_configuration.this', 'aws_s3_bucket_policy.this',
        'aws_rds_cluster.this', 'aws_rds_cluster_instance.writer', 'aws_rds_cluster_instance.reader',
        'aws_db_instance.this', 'aws_vpc_security_group_ingress_rule.data',
        'aws_elasticache_replication_group.cache', 'aws_elasticache_replication_group.queue',
        'aws_ecr_repository.this', 'aws_iam_role_policy.web_task', 'aws_iam_role_policy.ops_task',
        'aws_iam_role_policy.console_read', 'aws_iam_role_policy.github_deploy',
        'aws_s3_bucket_public_access_block.db_dumps', 'aws_s3_bucket_ownership_controls.db_dumps',
        'aws_s3_bucket_server_side_encryption_configuration.db_dumps', 'aws_s3_bucket_policy.db_dumps',
        'aws_iam_role_policy.db_dump_task',
    ] as $reference) {
        expect($posture)->toContain($reference);
    }
});

it('covers every storage, database, cache and NAT resource the module declares', function (): void {
    $source = TerraformFiles::moduleSource();
    $posture = TerraformFiles::file('posture.tf');

    foreach ([
        'aws_s3_bucket', 'aws_s3_bucket_public_access_block', 'aws_rds_cluster', 'aws_rds_cluster_instance',
        'aws_db_instance', 'aws_elasticache_replication_group', 'aws_nat_gateway', 'aws_eip',
    ] as $type) {
        $names = TerraformFiles::declarations($source, 'resource', $type);

        expect($names)->not->toBe([], $type);

        foreach ($names as $name) {
            expect($posture)->toContain("{$type}.{$name}");
        }
    }
});

it('keeps the dumps bucket private and short-lived', function (): void {
    $source = TerraformFiles::moduleSource();
    $normalise = static fn (?string $block): string => (string) preg_replace('/\s+/', ' ', (string) $block);

    $access = $normalise(TerraformFiles::block($source, 'resource "aws_s3_bucket_public_access_block" "db_dumps"'));
    $lifecycle = $normalise(TerraformFiles::block($source, 'resource "aws_s3_bucket_lifecycle_configuration" "db_dumps"'));
    $bucket = $normalise(TerraformFiles::block($source, 'resource "aws_s3_bucket" "db_dumps"'));

    expect($access)->not->toBe('')
        ->and($lifecycle)->not->toBe('')
        ->and($bucket)->not->toBe('');

    foreach (['block_public_acls', 'block_public_policy', 'ignore_public_acls', 'restrict_public_buckets'] as $flag) {
        expect($access)->toContain("{$flag} = true");
    }

    expect($lifecycle)->toContain('days = 1')
        ->and($bucket)->toContain('force_destroy = false')
        ->and($source)->not->toContain('aws_s3_bucket_acl');
});

it('lets the dump task only put dump objects', function (): void {
    $block = (string) TerraformFiles::block(TerraformFiles::moduleSource(), 'resource "aws_iam_role_policy" "db_dump_task"');

    expect($block)->not->toBe('')
        ->and(TerraformFiles::actionLists($block))->toBe(['s3:PutObject']);
});

it('adds dump rights to the deploy role only behind db_dump_enabled', function (): void {
    $block = (string) TerraformFiles::block(TerraformFiles::file('github.tf'), 'resource "aws_iam_role_policy" "github_deploy"');

    expect($block)->not->toBe('')
        ->and(preg_match('/var\.db_dump_enabled\s*\?\s*\[\s*\{\s*Sid\s*=\s*"DumpDownloads"/', $block))->toBe(1)
        ->and(preg_match('/var\.db_dump_enabled\s*\?\s*\[\s*local\.db_dump_task_role_arn\s*\]/', $block))->toBe(1)
        ->and(array_count_values(TerraformFiles::actionLists($block))['s3:GetObject'] ?? 0)->toBe(1);
});

/** The example root, next to the module. */
$example = 'terraform/examples/minimal';

/** One file of the example root, full-line comments stripped. */
$exampleFile = static fn (string $relative): string => (string) preg_replace(
    '/^[ \t]*(#|\/\/).*$/m',
    '',
    (string) file_get_contents(PackageFiles::path($example.'/'.$relative)),
);

it('runs the Terraform checks in CI', function () use ($example): void {
    $job = PackageFiles::ciWorkflow()['jobs']['terraform'] ?? null;

    expect($job)->toBeArray();

    $steps = array_values($job['steps']);
    $runs = implode("\n", array_map(static fn (array $step): string => (string) ($step['run'] ?? ''), $steps));

    foreach ([
        'terraform fmt -check -recursive terraform', 'terraform init -backend=false',
        'terraform validate', 'tflint --config=', 'terraform test',
    ] as $command) {
        expect($runs)->toContain($command);
    }

    $directories = array_values(array_filter(array_map(
        static fn (array $step): ?string => $step['working-directory'] ?? null,
        $steps,
    )));

    expect($directories)->toContain(TerraformFiles::Module)
        ->and($directories)->toContain($example);

    foreach (['hashicorp/setup-terraform' => 'terraform_version', 'terraform-linters/setup-tflint' => 'tflint_version'] as $action => $input) {
        $matching = array_values(array_filter($steps, static fn (array $step): bool => str_starts_with((string) ($step['uses'] ?? ''), $action.'@')));

        expect($matching)->toHaveCount(1, $action);

        $version = (string) ($matching[0]['with'][$input] ?? '');

        expect($version)->not->toBe('', $action)
            ->and(strtolower($version))->not->toBe('latest', $action);
    }
});

it('keeps Composer out of the Terraform job', function (): void {
    $jobs = array_keys(PackageFiles::installingJobs());
    sort($jobs);

    expect($jobs)->toBe(['style', 'tests']);
});

it('ships an example mode the console parses', function () use ($example): void {
    $mode = CurrentMode::fromTfvars((string) file_get_contents(PackageFiles::path($example.'/mode.auto.tfvars')));

    expect($mode->mode)->toBe('minimal')
        ->and($mode->overrides)->toBe([])
        ->and(InfraModes::fromJson((string) file_get_contents(TerraformFiles::moduleDir().'/infra-modes.json'))->has('minimal'))->toBeTrue();
});

it('points the example at the module and both providers', function () use ($exampleFile): void {
    $main = $exampleFile('main.tf');
    $buckets = (string) preg_replace('/\s+/', ' ', $main);

    expect($main)->toContain('source = "../../modules/laravel-fargate-app"')
        ->and(preg_replace('/\s+/', ' ', $main))->toContain('aws.us_west_2 = aws.us_west_2')
        ->and(preg_match('/s3_buckets = \{ [A-Za-z_][A-Za-z0-9_-]* = \{/', $buckets))->toBe(1);
});

it("asserts the sprint's security properties on the example plan", function () use ($exampleFile): void {
    $tests = $exampleFile('tests/plan.tftest.hcl');

    foreach (['plans_one_nat_gateway', 'buckets_are_private', 'storage_is_encrypted', 'database_is_not_public', 'task_roles_are_least_privilege'] as $run) {
        $block = (string) TerraformFiles::block($tests, "run \"{$run}\"");

        expect($block)->not->toBe('', $run)
            ->and(preg_match('/^[ \t]*command[ \t]*=[ \t]*plan[ \t]*$/m', $block))->toBe(1, $run)
            ->and(preg_match('/^[ \t]*assert[ \t]*\{/m', $block))->toBe(1, $run);

        if ($run !== 'plans_one_nat_gateway') {
            expect($block)->toContain('output.security_posture', $run);
        }
    }

    $output = (string) TerraformFiles::block($exampleFile('outputs.tf'), 'output "security_posture"');

    expect($output)->toContain('module.app.security_posture');
});
