<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use LaravelAwsOps\Support\AwsKit;
use LaravelAwsOps\Tests\Support\PackageFiles;

beforeEach(function (): void {
    $this->example = PackageFiles::path('examples/fresh-app');
    $this->dir = sys_get_temp_dir().'/awsops-example-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    copy($this->example.'/composer.json', $this->dir.'/composer.json');

    $this->app->setBasePath($this->dir);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->dir);
});

it("commits the scaffold's current output in the fresh app", function (): void {
    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'fresh-app', '--region' => 'eu-west-1']))->toBe(0);

    foreach (AwsKit::files() as $target => $file) {
        expect(is_file($this->example.'/'.$target))->toBeTrue("examples/fresh-app/{$target} is missing (re-scaffold the example)");
        expect(file_get_contents($this->dir.'/'.$target) === file_get_contents($this->example.'/'.$target))
            ->toBeTrue("examples/fresh-app/{$target} differs from the scaffold's output (re-scaffold the example)");
    }

    foreach (['docker/entrypoint.sh', 'docker/run-for-role.sh'] as $script) {
        expect(is_executable($this->example.'/'.$script))->toBe(is_executable($this->dir.'/'.$script), $script)
            ->and(is_executable($this->example.'/'.$script))->toBeTrue($script);
    }
});

it('scaffolds the example on the platform PHP', function (): void {
    /** @var array{config: array{platform: array{php: string}}} $composer */
    $composer = json_decode((string) file_get_contents($this->example.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $platform = $composer['config']['platform']['php'];

    expect(Artisan::call('ops:aws:scaffold', ['--name' => 'fresh-app', '--region' => 'eu-west-1']))->toBe(0)
        ->and(Artisan::output())->toContain("PHP 8.6 (composer.json config.platform.php {$platform})")
        ->and((string) file_get_contents($this->example.'/Dockerfile'))->toContain('ARG PHP_VERSION=8.6');
});
