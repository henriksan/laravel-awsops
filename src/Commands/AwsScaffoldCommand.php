<?php

declare(strict_types=1);

namespace LaravelAwsOps\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LaravelAwsOps\Support\AwsKit;
use Throwable;

/**
 * Publishes the AWS Fargate kit (AwsKit::files()) into the host app: the
 * Dockerfile, the container scripts and the aws/terraform root. Every input
 * is resolved and every target checked before anything is written; existing
 * files are kept unless --force, and a symlink or a path that leads outside
 * the app is refused. Writes nothing outside base_path().
 */
final class AwsScaffoldCommand extends Command
{
    protected $signature = 'ops:aws:scaffold
        {--name= : App name: 2-20 lowercase letters, digits and hyphens (default: APP_NAME slugged)}
        {--region= : AWS region (default: ops.aws.region)}
        {--php= : PHP version of the image (default: chosen from composer.json and composer.lock)}
        {--force : Overwrite files that exist}';

    protected $description = 'Publish the AWS Fargate kit (Terraform root, Dockerfile, supervisor, workflows) into this app';

    public function handle(Filesystem $files): int
    {
        $name = $this->stringOption('name') ?? Str::slug((string) config('app.name'));

        if (! AwsKit::validName($name)) {
            $this->error("Invalid app name '{$name}': 2-20 characters of lowercase letters, digits and single hyphens, starting with a letter (pass --name).");

            return self::FAILURE;
        }

        $region = $this->stringOption('region') ?? (string) config('ops.aws.region');

        if (! AwsKit::validRegion($region)) {
            $this->error("Invalid region '{$region}': an AWS region such as eu-west-1 (pass --region).");

            return self::FAILURE;
        }

        $composer = $this->readJson('composer.json', true);
        $php = $this->stringOption('php');

        if ($php !== null) {
            if (! AwsKit::validPhp($php)) {
                $this->error("Invalid --php '{$php}': major.minor, at least ".AwsKit::MinimumPhp.'.');

                return self::FAILURE;
            }

            $phpSource = 'the --php option';
        } else {
            try {
                ['version' => $php, 'source' => $phpSource] = AwsKit::phpVersion($composer, $this->readJson('composer.lock', false), PHP_VERSION);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());
                $this->error('Nothing was written.');

                return self::FAILURE;
            }
        }

        $base = realpath(base_path());

        if ($base === false) {
            $this->error('The app directory cannot be resolved. Nothing was written.');

            return self::FAILURE;
        }

        $refused = [];

        foreach (array_keys(AwsKit::files()) as $target) {
            $reason = $this->unsafe($base, $target);

            if ($reason !== null) {
                $refused[$target] = $reason;
            }
        }

        if ($refused !== []) {
            foreach ($refused as $target => $reason) {
                $this->line('  '.str_pad('refused', 9)." {$target} ({$reason})");
            }
            $this->error('Nothing was written.');

            return self::FAILURE;
        }

        $this->info("Scaffolding the AWS kit for \"{$name}\" in {$region}; PHP {$php} ({$phpSource}).");

        $require = $composer['require'] ?? null;

        if (! is_array($require) || ! array_key_exists('laravel/octane', $require)) {
            $this->warn('laravel/octane is not required: run composer require laravel/octane (the image serves with Octane on FrankenPHP).');
        }

        $counts = ['wrote' => 0, 'overwrote' => 0, 'skipped' => 0];

        foreach (AwsKit::files() as $target => $file) {
            $path = $base.'/'.$target;

            if (file_exists($path) && ! $this->option('force')) {
                $counts['skipped']++;
                $this->line('  '.str_pad('skipped', 9)." {$target} (exists; --force overwrites it)");

                continue;
            }

            $status = file_exists($path) ? 'overwrote' : 'wrote';

            try {
                $files->ensureDirectoryExists(dirname($path));
                $files->put($path, AwsKit::render((string) file_get_contents(AwsKit::packagePath($file['source'])), $name, $region, $php));

                if ($file['executable']) {
                    chmod($path, 0755);
                }
            } catch (Throwable $e) {
                $this->error("Could not write {$target}: ".$e::class);

                return self::FAILURE;
            }

            $counts[$status]++;
            $this->line('  '.str_pad($status, 9)." {$target}");
        }

        $this->newLine();
        $this->line("Wrote {$counts['wrote']}, overwrote {$counts['overwrote']}, skipped {$counts['skipped']}.");
        $this->newLine();
        $this->line('Next steps:');

        foreach ($this->nextSteps($name) as $index => $step) {
            $this->line(sprintf('  %d. %s', $index + 1, $step));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function nextSteps(string $name): array
    {
        return [
            'Edit aws/terraform/app.auto.tfvars: domain_name, route53_zone_id, github_repository (and db_dump_enabled).',
            'Once per account: create an S3 bucket for Terraform state and an IAM role GitHub can assume for repo:<owner>/<repo>:ref:refs/heads/main with rights to apply this stack (the module\'s deploy role never applies).',
            'First apply by hand: cd aws/terraform && cp backend.hcl.example backend.hcl (fill in the bucket) && terraform init -backend-config=backend.hcl && terraform apply.',
            "Fill the {$name}/app secret with APP_KEY (and every key in secret_keys) before the tasks start.",
            'GitHub repository variables: AWS_DEPLOY_ROLE_ARN (terraform output github_deploy_role_arn), AWS_TERRAFORM_ROLE_ARN, TF_STATE_BUCKET, optionally AWS_APP_URL; secret COMPOSER_AUTH if Composer needs credentials.',
            'Ops console: OPS_GITHUB_REPO=<owner/repo> and OPS_GITHUB_INFRA_WORKFLOW=aws-infra.yml.',
        ];
    }

    /** Why writing $target under $base is unsafe, or null when it is safe. */
    private function unsafe(string $base, string $target): ?string
    {
        $path = $base.'/'.$target;

        // is_link first: file_exists follows links and misses dangling ones.
        if (is_link($path)) {
            return 'is a symlink';
        }

        if (is_dir($path)) {
            return 'is a directory';
        }

        $ancestor = dirname($path);

        while (! file_exists($ancestor) && ! is_link($ancestor) && $ancestor !== dirname($ancestor)) {
            $ancestor = dirname($ancestor);
        }

        $real = realpath($ancestor);

        if ($real === false || ($real !== $base && ! str_starts_with($real, $base.'/'))) {
            return 'leads outside the app';
        }

        return null;
    }

    /**
     * @return array<mixed>|null
     */
    private function readJson(string $file, bool $noteMissing): ?array
    {
        $path = base_path($file);

        if (! is_file($path)) {
            if ($noteMissing) {
                $this->line("No {$file} in ".$this->relative(base_path()).'.');
            }

            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            $this->line("{$file} is not valid JSON; ignored.");

            return null;
        }

        return $decoded;
    }

    private function relative(string $path): string
    {
        $cwd = getcwd();

        if ($cwd !== false && ($path === $cwd || str_starts_with($path, $cwd.'/'))) {
            $relative = ltrim(substr($path, strlen($cwd)), '/');

            return $relative === '' ? '.' : $relative;
        }

        return $path;
    }

    private function stringOption(string $key): ?string
    {
        $value = $this->option($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
