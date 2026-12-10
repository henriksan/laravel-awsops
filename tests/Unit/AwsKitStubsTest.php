<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use LaravelAwsOps\GitHub\CurrentMode;
use LaravelAwsOps\GitHub\InfraModes;
use LaravelAwsOps\Support\AwsKit;
use LaravelAwsOps\Tests\Support\AwsKitFiles;
use LaravelAwsOps\Tests\Support\PackageFiles;
use LaravelAwsOps\Tests\Support\TerraformFiles;

/**
 * The [program:x] sections of supervisord.conf: name => body.
 *
 * @return array<string, string>
 */
$programs = static function (): array {
    preg_match_all('/^\[program:([a-z-]+)\]\n(.*?)(?=^\[|\z)/ms', AwsKitFiles::stub('docker/supervisord.conf'), $matches, PREG_SET_ORDER);

    $programs = [];
    foreach ($matches as $match) {
        $programs[$match[1]] = $match[2];
    }

    return $programs;
};

$setting = static function (string $body, string $key): string {
    preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $body, $match);

    return trim($match[1] ?? '');
};

$moduleStopTimeout = static function (): int {
    preg_match('/stopTimeout\s*=\s*(\d+)/', TerraformFiles::file('ecs.tf'), $match);

    return (int) $match[1];
};

it('runs no telemetry agent and takes the telemetry queue last', function () use ($programs, $setting): void {
    $conf = AwsKitFiles::stub('docker/supervisord.conf');
    $config = require PackageFiles::path('config/ops.php');

    expect(array_keys($programs()))->toBe(['octane', 'queue', 'scheduler'])
        ->and($conf)->not->toContain('nightwatch')
        ->not->toContain('nightowl')
        ->not->toContain(':agent')
        ->and($setting($programs()['queue'], 'command'))->toMatch('/--queue="\$\{QUEUE_NAMES:-default\},\$\{OPS_TELEMETRY_QUEUE:-ops-telemetry\}"/')
        ->and($config['telemetry']['queue'])->toBe('ops-telemetry');
});

it('runs Octane in every role and the background programs per role', function () use ($programs, $setting): void {
    expect($setting($programs()['octane'], 'command'))->not->toContain('run-for-role.sh')
        ->and($setting($programs()['queue'], 'command'))->toStartWith('/app/docker/run-for-role.sh ')
        ->and($setting($programs()['scheduler'], 'command'))->toStartWith('/app/docker/run-for-role.sh ');
});

it('stops every program before ECS kills the task', function () use ($programs, $setting, $moduleStopTimeout): void {
    $stopTimeout = $moduleStopTimeout();

    expect($stopTimeout)->toBe(120);

    foreach ($programs() as $name => $body) {
        expect((int) $setting($body, 'stopwaitsecs'))->toBeGreaterThan(0, $name)->toBeLessThan($stopTimeout, $name);
    }

    preg_match('/--timeout=(\d+)/', $setting($programs()['queue'], 'command'), $timeout);

    expect((int) $timeout[1])->toBeLessThan((int) $setting($programs()['queue'], 'stopwaitsecs'));
});

it('defines every environment value supervisord expands', function (): void {
    preg_match_all('/%\(ENV_([A-Z_]+)\)s/', AwsKitFiles::stub('docker/supervisord.conf'), $expanded);
    preg_match('/^ENV (.+)$/m', AwsKitFiles::stub('Dockerfile'), $env);

    expect($expanded[1])->not->toBeEmpty();

    foreach (array_unique($expanded[1]) as $name) {
        expect($env[1])->toMatch('/(^| )'.$name.'=\S+/', $name);
    }
});

it('idles background programs on web, runs them on ops or unset, refuses other roles', function (): void {
    AwsKitFiles::requireBinaries(['sh', 'timeout']);

    $script = PackageFiles::path('stubs/aws/docker/run-for-role.sh');
    $cwd = sys_get_temp_dir();

    [$exit, $out] = AwsKitFiles::runShell('sh '.escapeshellarg($script).' echo ran', ['CONTAINER_ROLE' => 'ops'], $cwd);
    expect($exit)->toBe(0)->and(trim($out))->toBe('ran');

    [$exit, $out] = AwsKitFiles::runShell('sh '.escapeshellarg($script).' echo ran', ['CONTAINER_ROLE' => false], $cwd);
    expect($exit)->toBe(0)->and(trim($out))->toBe('ran');

    [$exit, $out, $err] = AwsKitFiles::runShell('sh '.escapeshellarg($script).' echo ran', ['CONTAINER_ROLE' => 'bogus'], $cwd);
    expect($exit)->toBe(1)->and($out)->not->toContain('ran')->and($err)->toContain("'bogus'");

    [$exit, $out] = AwsKitFiles::runShell('timeout 1 sh '.escapeshellarg($script).' echo ran', ['CONTAINER_ROLE' => 'web'], $cwd);
    // Killed by timeout, never ran: GNU timeout exits 124, BusyBox's 143 (128 + TERM).
    expect($exit)->toBeIn([124, 143])->and($out)->not->toContain('ran');
});

it('checks the role, caches the config and starts supervisord', function (): void {
    AwsKitFiles::requireBinaries(['sh']);

    $dir = sys_get_temp_dir().'/awsops-entrypoint-'.bin2hex(random_bytes(4));
    $bin = $dir.'/bin';
    $log = $dir.'/calls.log';
    mkdir($bin, 0777, true);

    $fake = static function (string $name, int $exit) use ($bin, $log): void {
        file_put_contents($bin.'/'.$name, "#!/bin/sh\necho \"{$name} \$*\" >> ".escapeshellarg($log)."\nexit {$exit}\n");
        chmod($bin.'/'.$name, 0755);
    };

    $run = static function (string $role) use ($dir, $bin): int {
        $env = ['PATH' => $bin.':'.getenv('PATH'), 'CONTAINER_ROLE' => $role];

        return AwsKitFiles::runShell('sh '.escapeshellarg(PackageFiles::path('stubs/aws/docker/entrypoint.sh')), $env, $dir)[0];
    };

    $calls = static fn (): array => is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];

    try {
        $fake('php', 0);
        $fake('supervisord', 0);

        expect($run('bogus'))->toBe(1)->and($calls())->toBe([]);

        expect($run('web'))->toBe(0)->and($calls())->toBe([
            'php artisan optimize --no-interaction',
            'supervisord -c /etc/supervisor/conf.d/app.conf',
        ]);

        unlink($log);
        mkdir($dir.'/vendor/filament/filament', 0777, true);
        expect($run('ops'))->toBe(0)->and($calls())->toBe([
            'php artisan optimize --no-interaction',
            'php artisan filament:optimize --no-interaction',
            'supervisord -c /etc/supervisor/conf.d/app.conf',
        ]);

        unlink($log);
        $fake('php', 1);
        $exit = $run('web');
        $last = $calls();
        expect($exit)->toBe(0)->and(end($last))->toBe('supervisord -c /etc/supervisor/conf.d/app.conf');
    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

it('builds a non-root FrankenPHP image without baking secrets', function (): void {
    $dockerfile = AwsKitFiles::stub('Dockerfile');
    $entrypoint = AwsKitFiles::stub('docker/entrypoint.sh');

    preg_match('/variable "container_port"\s*\{[^}]*default\s*=\s*(\d+)/s', TerraformFiles::file('variables.tf'), $port);

    expect(strpos($dockerfile, 'ARG PHP_VERSION=__AWSOPS_PHP_VERSION__'))->toBeLessThan(strpos($dockerfile, "\nFROM "))
        ->and($dockerfile)->toMatch('/^FROM dunglas\/frankenphp:\$\{FRANKENPHP_VERSION\}-php\$\{PHP_VERSION\}-bookworm/m')
        ->toMatch('/^USER www-data$/m')
        ->toMatch('/^EXPOSE '.$port[1].'$/m')
        ->toContain('COPY docker/supervisord.conf /etc/supervisor/conf.d/app.conf')
        ->toContain('frankenphp-worker.php')
        ->toContain('--mount=type=secret,id=composer_auth')
        ->toContain('composer install --no-dev')
        ->not->toContain('--caddyfile')
        ->not->toMatch('/^COPY\s+\.env/m')
        ->and($entrypoint)->toContain('/etc/supervisor/conf.d/app.conf');
});

it('keeps secrets and dependencies out of the build context', function (): void {
    $lines = array_map('trim', explode("\n", AwsKitFiles::stub('dockerignore')));

    foreach (['.env', '.env.*', '!.env.example', 'auth.json', '.git', 'vendor', 'node_modules'] as $entry) {
        expect($lines)->toContain($entry);
    }

    foreach (['packages', 'composer.lock', 'docker'] as $kept) {
        expect($lines)->not->toContain($kept);
    }
});

it('serves production PHP settings', function (): void {
    expect(AwsKitFiles::stub('docker/php.ini'))
        ->toMatch('/^display_errors = Off$/m')
        ->toMatch('/^expose_php = Off$/m')
        ->toMatch('/^zend\.assertions = -1$/m')
        ->toMatch('/^log_errors = On$/m');
});

it('roots Terraform on the packaged module with both providers', function (): void {
    $main = AwsKitFiles::stub('terraform/main.tf');

    preg_match('/^\s*source\s*=\s*"([^"]+)"/m', $main, $source);

    expect($source[1])->toBe('../../vendor/henriksan/laravel-awsops/terraform/modules/laravel-fargate-app');

    preg_match('#^\.\./\.\./vendor/([^/]+/[^/]+)/(.+)$#', $source[1], $parts);

    expect($parts[1])->toBe(PackageFiles::composer()['name'])
        ->and(is_file(PackageFiles::path($parts[2].'/main.tf')))->toBeTrue()
        ->and($main)->toMatch('/aws\.us_west_2\s*=\s*aws\.us_west_2/')
        ->toMatch('/infra_modes_file\s*=\s*"\$\{path\.module\}\/infra-modes\.json"/');
});

it('pins the same Terraform and provider versions as the example', function (): void {
    $read = static function (string $source): array {
        preg_match('/required_version\s*=\s*"([^"]+)"/', $source, $required);
        preg_match('/aws\s*=\s*\{[^}]*version\s*=\s*"([^"]+)"/s', $source, $aws);

        return [$required[1], $aws[1]];
    };

    $versions = AwsKitFiles::stub('terraform/versions.tf');

    expect($read($versions))->toBe($read((string) file_get_contents(PackageFiles::path('terraform/examples/minimal/versions.tf'))))
        ->and($versions)->toMatch('/backend "s3" \{\}/');
});

it('documents every root variable and output', function (): void {
    foreach (['variables.tf' => 'variable', 'outputs.tf' => 'output'] as $file => $kind) {
        $source = AwsKitFiles::stub('terraform/'.$file);

        preg_match_all('/^'.$kind.' "([a-z_]+)"/m', $source, $names);
        expect($names[1])->not->toBeEmpty();

        foreach ($names[1] as $name) {
            expect(TerraformFiles::block($source, $kind.' "'.$name.'"'))->toContain('description =', $name);
        }
    }
});

it('ships a mode the console parses', function (): void {
    $mode = CurrentMode::fromTfvars(AwsKitFiles::stub('terraform/mode.auto.tfvars'));
    $modes = InfraModes::fromJson((string) file_get_contents(PackageFiles::path(AwsKit::files()['aws/terraform/infra-modes.json']['source'])));

    expect($mode->mode)->toBe('minimal')
        ->and($mode->overrides)->toBe([])
        ->and($modes->has('minimal'))->toBeTrue();
});

it('keeps the root\'s tfvars and lock file in git', function (): void {
    $lines = array_map('trim', explode("\n", AwsKitFiles::stub('terraform/gitignore')));

    foreach (['*.tfvars', '!app.auto.tfvars', '!mode.auto.tfvars', 'backend.hcl', '*.tfstate'] as $entry) {
        expect($lines)->toContain($entry);
    }

    foreach ($lines as $line) {
        if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '!')) {
            continue;
        }

        $pattern = '/^'.str_replace(['\*', '\?'], ['[^\/]*', '.'], preg_quote(rtrim($line, '/'), '/')).'$/';
        expect(preg_match($pattern, '.terraform.lock.hcl'))->toBe(0, $line);
    }
});

it('asserts the house rules on the root\'s own plan', function (): void {
    $test = AwsKitFiles::stub('terraform/tests/plan.tftest.hcl');

    foreach (['plans_one_nat_gateway', 'plans_one_nat_in_max', 'buckets_are_private', 'storage_is_encrypted', 'database_is_not_public', 'task_roles_are_least_privilege', 'dumps_stay_private'] as $run) {
        expect($test)->toContain('run "'.$run.'"');
    }

    preg_match_all('/source\s*=\s*"([^"]+)"/', $test, $sources);

    expect($sources[1])->toHaveCount(2);

    foreach ($sources[1] as $source) {
        expect($source)->toEndWith('terraform/modules/laravel-fargate-app/tests/mocks')
            ->and(is_dir(PackageFiles::path(TerraformFiles::Module.'/tests/mocks')))->toBeTrue();
    }
});

it('names the files bucket the way the module does', function (): void {
    preg_match('/AWS_BUCKET\s*=\s*"\$\{var\.name\}-files-\$\{[^}]*account_id\}"/', AwsKitFiles::stub('terraform/main.tf'), $root);
    preg_match('/bucket_names\s*=\s*\{\s*for k, _ in var\.s3_buckets\s*:\s*k\s*=>\s*"\$\{var\.name\}-\$\{k\}-\$\{local\.account_id\}"/', TerraformFiles::file('s3.tf'), $module);

    expect($root)->not->toBeEmpty()->and($module)->not->toBeEmpty();
});

it('ships no account id but the documented fake', function (): void {
    $pattern = '/\b\d{12}\b/';

    foreach (AwsKitFiles::allStubFiles() as $stub) {
        $text = str_replace('123456789012', '', (string) file_get_contents(PackageFiles::path($stub)));

        expect(preg_match($pattern, $text, $match))->toBe(0, $stub.': '.($match[0] ?? ''));
    }

    expect(preg_match($pattern, 'arn:aws:iam::'.str_repeat('4', 12).':role/x'))->toBe(1);
});
