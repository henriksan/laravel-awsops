<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use LaravelAwsOps\Support\AwsKit;
use LaravelAwsOps\Tests\Support\PackageFiles;

/** The 22 files the kit publishes, sorted. */
$kitTargets = [
    '.dockerignore',
    '.github/workflows/aws-artisan.yml',
    '.github/workflows/aws-build.yml',
    '.github/workflows/aws-db-dump.yml',
    '.github/workflows/aws-deploy.yml',
    '.github/workflows/aws-infra.yml',
    'Dockerfile',
    'aws/terraform/.gitignore',
    'aws/terraform/app.auto.tfvars',
    'aws/terraform/backend.hcl.example',
    'aws/terraform/infra-modes.json',
    'aws/terraform/main.tf',
    'aws/terraform/mode.auto.tfvars',
    'aws/terraform/outputs.tf',
    'aws/terraform/providers.tf',
    'aws/terraform/tests/plan.tftest.hcl',
    'aws/terraform/variables.tf',
    'aws/terraform/versions.tf',
    'docker/entrypoint.sh',
    'docker/php.ini',
    'docker/run-for-role.sh',
    'docker/supervisord.conf',
];

/**
 * Every file under $dir, relative, sorted, symlinks not followed.
 *
 * @return list<string>
 */
$filesUnder = static function (string $dir): array {
    $files = [];

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && ($file->isFile() || $file->isLink())) {
            $files[] = substr($file->getPathname(), strlen($dir) + 1);
        }
    }

    sort($files);

    return $files;
};

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/awsops-scaffold-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3","laravel/octane":"^2.0"}}');

    $this->outside = sys_get_temp_dir().'/awsops-outside-'.bin2hex(random_bytes(4));
    mkdir($this->outside);

    $this->originalBase = base_path();
    $this->app->setBasePath($this->dir);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->dir);
    (new Filesystem)->deleteDirectory($this->outside);
});

it('offers ops:aws:scaffold with both roles off', function (): void {
    expect(config('ops.agent.enabled'))->toBeFalse()
        ->and(config('ops.console.enabled'))->toBeFalse()
        ->and(Artisan::all())->toHaveKey('ops:aws:scaffold');
});

it('writes every kit file and names each one', function () use ($filesUnder, $kitTargets): void {
    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and(array_values(array_diff($filesUnder($this->dir), ['composer.json'])))->toBe($kitTargets)
        ->and($output)->toContain('Wrote 22, overwrote 0, skipped 0.');

    foreach ($kitTargets as $target) {
        expect(preg_match_all('/^\s+wrote\s+'.preg_quote($target, '/').'$/m', $output))->toBe(1, $target);
    }
});

it('renders the name, region and PHP version', function () use ($filesUnder): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']))->toBe(0);

    $tfvars = (string) file_get_contents($this->dir.'/aws/terraform/app.auto.tfvars');

    expect($tfvars)->toMatch('/^name\s+= "shop"$/m')
        ->toMatch('/^region\s+= "eu-west-1"$/m')
        ->toMatch('/^domain_name\s+= "shop\.example\.com"$/m')
        ->and((string) file_get_contents($this->dir.'/Dockerfile'))->toContain('ARG PHP_VERSION=8.6')
        ->and((string) file_get_contents($this->dir.'/aws/terraform/backend.hcl.example'))->toContain('key          = "shop/terraform.tfstate"')
        ->and((string) file_get_contents($this->dir.'/.github/workflows/aws-deploy.yml'))->toContain('APP_NAME: shop')
        ->toContain('AWS_REGION: eu-west-1')
        ->and((string) file_get_contents($this->dir.'/.github/workflows/aws-infra.yml'))->toContain("php-version: '8.6'");

    foreach ($filesUnder($this->dir) as $file) {
        expect((string) file_get_contents($this->dir.'/'.$file))->not->toContain('__AWSOPS_', $file);
    }
});

it('skips an existing file and keeps it', function () use ($filesUnder, $kitTargets): void {
    file_put_contents($this->dir.'/Dockerfile', 'custom');

    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and((string) file_get_contents($this->dir.'/Dockerfile'))->toBe('custom')
        ->and($output)->toMatch('/^\s+skipped\s+Dockerfile \(exists; --force overwrites it\)$/m')
        ->and($output)->toContain('Wrote 21, overwrote 0, skipped 1.')
        ->and(array_values(array_diff($filesUnder($this->dir), ['composer.json'])))->toBe($kitTargets);
});

it('overwrites with --force', function (): void {
    file_put_contents($this->dir.'/Dockerfile', 'custom');

    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1', '--force' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and((string) file_get_contents($this->dir.'/Dockerfile'))
        ->toBe(AwsKit::render((string) file_get_contents(PackageFiles::path('stubs/aws/Dockerfile')), 'shop', 'eu-west-1', '8.6'))
        ->and($output)->toMatch('/^\s+overwrote\s+Dockerfile$/m')
        ->and($output)->toContain('overwrote 1');
});

it('makes the shell scripts executable and nothing else', function (): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']))->toBe(0);

    clearstatcache();

    expect(fileperms($this->dir.'/docker/entrypoint.sh') & 0111)->not->toBe(0)
        ->and(fileperms($this->dir.'/docker/run-for-role.sh') & 0111)->not->toBe(0)
        ->and(fileperms($this->dir.'/Dockerfile') & 0111)->toBe(0)
        ->and(fileperms($this->dir.'/aws/terraform/main.tf') & 0111)->toBe(0);
});

it('refuses an invalid name and writes nothing', function (string $name) use ($filesUnder): void {
    $exit = Artisan::call('ops:aws:scaffold', ['--name' => $name, '--region' => 'eu-west-1']);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('2-20 characters of lowercase letters, digits and single hyphens')
        ->and($filesUnder($this->dir))->toBe(['composer.json']);
})->with(['Shop', 'a', '1shop', 'shop--app', 'shop-', 'a-name-that-is-far-too-long']);

it('refuses an invalid region and writes nothing', function (string $region) use ($filesUnder): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => $region]))->toBe(1)
        ->and(Artisan::output())->toContain('Invalid region')
        ->and($filesUnder($this->dir))->toBe(['composer.json']);
})->with(['EU-WEST-1', 'moon']);

it('derives the name from APP_NAME', function (): void {
    config(['app.name' => 'My Shop']);

    expect(Artisan::call('ops:aws:scaffold', ['--region' => 'eu-west-1']))->toBe(0)
        ->and((string) file_get_contents($this->dir.'/aws/terraform/app.auto.tfvars'))->toMatch('/^name\s+= "my-shop"$/m');
});

it('refuses to write through a symlinked file, even with --force', function () use ($filesUnder): void {
    file_put_contents($this->outside.'/target', 'outside');
    symlink($this->outside.'/target', $this->dir.'/Dockerfile');

    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1', '--force' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('refused   Dockerfile (is a symlink)')
        ->and($output)->toContain('Nothing was written.')
        ->and((string) file_get_contents($this->outside.'/target'))->toBe('outside')
        ->and($filesUnder($this->dir))->toBe(['Dockerfile', 'composer.json']);
});

it('refuses a directory that leads outside the app', function () use ($filesUnder): void {
    symlink($this->outside, $this->dir.'/docker');

    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('refused')
        ->and($output)->toContain('leads outside the app')
        ->and($filesUnder($this->outside))->toBe([])
        ->and(file_exists($this->dir.'/Dockerfile'))->toBeFalse();
});

it('copies the module\'s infra modes verbatim', function (): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']))->toBe(0)
        ->and((string) file_get_contents($this->dir.'/aws/terraform/infra-modes.json'))
        ->toBe((string) file_get_contents(PackageFiles::path('terraform/modules/laravel-fargate-app/infra-modes.json')));
});

it('warns without laravel/octane and not with it', function (): void {
    Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    expect(Artisan::output())->not->toContain('composer require laravel/octane');

    (new Filesystem)->deleteDirectory($this->dir, true);
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3"}}');

    Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    expect(Artisan::output())->toContain('composer require laravel/octane');
});

it('reports where the PHP version came from', function (): void {
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3"},"config":{"platform":{"php":"8.6.1"}}}');
    Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    expect(Artisan::output())->toContain('PHP 8.6 (composer.json config.platform.php 8.6.1)');

    (new Filesystem)->deleteDirectory($this->dir, true);
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3"}}');
    file_put_contents($this->dir.'/composer.lock', '{"packages":[{"name":"symfony/console","require":{"php":">=8.6.1"}}],"packages-dev":[{"name":"acme/dev","require":{"php":">=8.7"}}]}');
    Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    expect(Artisan::output())->toContain('PHP 8.6 (composer.json require.php ^8.3 and composer.lock)')
        ->and((string) file_get_contents($this->dir.'/Dockerfile'))->toContain('ARG PHP_VERSION=8.6');

    (new Filesystem)->deleteDirectory($this->dir, true);
    preg_match('/^(\d+\.\d+)/', PHP_VERSION, $running);
    Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    $output = Artisan::output();
    expect($output)->toContain("PHP {$running[1]} (the running PHP ".PHP_VERSION)
        ->and($output)->toContain('No composer.json in');
});

it('refuses a PHP requirement it cannot read and writes nothing', function () use ($filesUnder): void {
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3@dev"}}');

    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('^8.3@dev')
        ->and($output)->toContain('Pass --php=')
        ->and($output)->toContain('Nothing was written.')
        ->and($filesUnder($this->dir))->toBe(['composer.json']);
});

it('refuses when no PHP the kit builds meets the requirements', function () use ($filesUnder): void {
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^7.4"}}');
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']))->toBe(1);
    $output = Artisan::output();
    expect($output)->toContain('No PHP the kit builds')
        ->and($output)->toContain('^7.4')
        ->and($filesUnder($this->dir))->toBe(['composer.json']);

    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3"}}');
    file_put_contents($this->dir.'/composer.lock', '{"packages":[{"name":"acme/old","require":{"php":"<8.6"}},{"name":"acme/new","require":{"php":">=8.6"}}]}');
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']))->toBe(1);
    $output = Artisan::output();
    // the package that excludes 8.6 is named; acme/new allows it
    expect($output)->toContain("acme/old '<8.6'")
        ->and($output)->not->toContain('acme/new')
        ->and($filesUnder($this->dir))->toBe(['composer.json', 'composer.lock']);
});

it('lets --php choose when composer cannot', function (): void {
    file_put_contents($this->dir.'/composer.json', '{"require":{"php":"^8.3@dev"}}');

    $exit = Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1', '--php' => '8.6']);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('PHP 8.6 (the --php option)')
        ->and((string) file_get_contents($this->dir.'/Dockerfile'))->toContain('ARG PHP_VERSION=8.6');
});

it('refuses an invalid --php', function (string $php) use ($filesUnder): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1', '--php' => $php]))->toBe(1)
        ->and(Artisan::output())->toContain("Invalid --php '{$php}'")
        ->and($filesUnder($this->dir))->toBe(['composer.json']);
})->with(['8', '8.2', 'eight']);

it('never writes into the package or Testbench\'s app', function (): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']))->toBe(0)
        ->and(file_exists(PackageFiles::path('Dockerfile')))->toBeFalse()
        ->and(file_exists($this->originalBase.'/Dockerfile'))->toBeFalse()
        ->and(file_exists($this->dir.'/Dockerfile'))->toBeTrue();
});

it('prints the next steps', function (): void {
    Artisan::call('ops:aws:scaffold', ['--name' => 'shop', '--region' => 'eu-west-1']);

    expect(Artisan::output())->toContain('Next steps:')
        ->toContain('aws/terraform/app.auto.tfvars')
        ->toContain('backend.hcl.example')
        ->toContain('APP_KEY')
        ->toContain('shop/app secret')
        ->toContain('AWS_DEPLOY_ROLE_ARN')
        ->toContain('AWS_TERRAFORM_ROLE_ARN')
        ->toContain('TF_STATE_BUCKET')
        ->toContain('OPS_GITHUB_INFRA_WORKFLOW=aws-infra.yml');
});
