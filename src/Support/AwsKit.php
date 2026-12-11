<?php

declare(strict_types=1);

namespace LaravelAwsOps\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * The AWS Fargate kit that ops:aws:scaffold publishes into a host app: the
 * manifest of stub files and their targets, the input rules, the image's PHP
 * version and the placeholder rendering. Plain PHP: no AWS SDK, no Filament.
 */
final class AwsKit
{
    public const string MinimumPhp = '8.6';

    /**
     * The PHP minors the kit's image is built for: the FrankenPHP
     * `1-php<minor>-bookworm` tags, the package's CI matrix, each allowed by
     * the package's own require.php.
     *
     * @var list<string>
     */
    public const array SupportedPhp = ['8.6'];

    public const string NameToken = '__AWSOPS_APP_NAME__';

    public const string RegionToken = '__AWSOPS_REGION__';

    public const string PhpToken = '__AWSOPS_PHP_VERSION__';

    private const string PhpHint = ' Pass --php=<major.minor> to choose the image\'s PHP yourself.';

    /**
     * Target (relative to the app) => package-relative source, in write order.
     *
     * @return array<string, array{source: string, executable: bool}>
     */
    public static function files(): array
    {
        $file = static fn (string $source, bool $executable = false): array => ['source' => $source, 'executable' => $executable];

        return [
            'Dockerfile' => $file('stubs/aws/Dockerfile'),
            '.dockerignore' => $file('stubs/aws/dockerignore'),
            'docker/entrypoint.sh' => $file('stubs/aws/docker/entrypoint.sh', true),
            'docker/run-for-role.sh' => $file('stubs/aws/docker/run-for-role.sh', true),
            'docker/supervisord.conf' => $file('stubs/aws/docker/supervisord.conf'),
            'docker/php.ini' => $file('stubs/aws/docker/php.ini'),
            'aws/terraform/versions.tf' => $file('stubs/aws/terraform/versions.tf'),
            'aws/terraform/providers.tf' => $file('stubs/aws/terraform/providers.tf'),
            'aws/terraform/main.tf' => $file('stubs/aws/terraform/main.tf'),
            'aws/terraform/variables.tf' => $file('stubs/aws/terraform/variables.tf'),
            'aws/terraform/outputs.tf' => $file('stubs/aws/terraform/outputs.tf'),
            'aws/terraform/app.auto.tfvars' => $file('stubs/aws/terraform/app.auto.tfvars'),
            'aws/terraform/mode.auto.tfvars' => $file('stubs/aws/terraform/mode.auto.tfvars'),
            'aws/terraform/infra-modes.json' => $file('terraform/modules/laravel-fargate-app/infra-modes.json'),
            'aws/terraform/backend.hcl.example' => $file('stubs/aws/terraform/backend.hcl.example'),
            'aws/terraform/.gitignore' => $file('stubs/aws/terraform/gitignore'),
            'aws/terraform/tests/plan.tftest.hcl' => $file('stubs/aws/terraform/tests/plan.tftest.hcl'),
            '.github/workflows/aws-build.yml' => $file('stubs/aws/workflows/aws-build.yml'),
            '.github/workflows/aws-deploy.yml' => $file('stubs/aws/workflows/aws-deploy.yml'),
            '.github/workflows/aws-artisan.yml' => $file('stubs/aws/workflows/aws-artisan.yml'),
            '.github/workflows/aws-infra.yml' => $file('stubs/aws/workflows/aws-infra.yml'),
            '.github/workflows/aws-db-dump.yml' => $file('stubs/aws/workflows/aws-db-dump.yml'),
        ];
    }

    public static function packagePath(string $relative): string
    {
        return dirname(__DIR__, 2).'/'.$relative;
    }

    /** The module's rule: 2-20 lowercase letters, digits and single hyphens, starting with a letter. */
    public static function validName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9-]{0,18}[a-z0-9]$/', $name) === 1 && ! str_contains($name, '--');
    }

    public static function validRegion(string $region): bool
    {
        return preg_match('/^[a-z]{2}(-[a-z]+)+-\d{1,2}$/', $region) === 1;
    }

    /** The --php check: major.minor, at least MinimumPhp (not limited to SupportedPhp). */
    public static function validPhp(string $version): bool
    {
        return preg_match('/^\d+\.\d+$/', $version) === 1 && version_compare($version, self::MinimumPhp, '>=');
    }

    /**
     * The image's PHP minor: config.platform.php when set, else the lowest
     * supported minor that composer.json require.php and every composer.lock
     * package requirement allow (packages-dev is never installed), else the
     * running PHP when nothing requires one.
     *
     * @param  array<mixed>|null  $composer  composer.json, decoded
     * @param  array<mixed>|null  $lock  composer.lock, decoded
     * @return array{version: string, source: string}
     *
     * @throws InvalidArgumentException
     */
    public static function phpVersion(?array $composer, ?array $lock, string $running): array
    {
        /** @var list<array{label: string, constraint: string, parsed: PhpConstraint}> $requirements */
        $requirements = [];
        $root = null;
        $fromLock = false;

        $add = static function (string $label, string $constraint) use (&$requirements): void {
            try {
                $parsed = PhpConstraint::parse($constraint);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Cannot read the PHP requirement of {$label} ('{$constraint}'): {$e->getMessage()}.".self::PhpHint);
            }

            $requirements[] = ['label' => $label, 'constraint' => $constraint, 'parsed' => $parsed];
        };

        $rootPhp = $composer['require']['php'] ?? null;

        if (is_string($rootPhp)) {
            $root = $rootPhp;
            $add('composer.json require.php', $rootPhp);
        }

        $packages = $lock['packages'] ?? [];

        foreach (is_array($packages) ? $packages : [] as $package) {
            $php = is_array($package) ? ($package['require']['php'] ?? null) : null;

            if (is_string($php)) {
                $fromLock = true;
                $add('composer.lock '.(is_string($package['name'] ?? null) ? $package['name'] : '(unnamed package)'), $php);
            }
        }

        $platform = $composer['config']['platform']['php'] ?? null;

        if ($platform !== null) {
            $shown = is_scalar($platform) ? (string) $platform : get_debug_type($platform);

            if (! is_string($platform) || preg_match('/^v?(\d+)\.(\d+)(\.\d+)?$/', $platform, $match) !== 1) {
                throw new InvalidArgumentException("composer.json config.platform.php '{$shown}' is not a PHP version.".self::PhpHint);
            }

            $minor = $match[1].'.'.$match[2];

            if (! in_array($minor, self::SupportedPhp, true)) {
                throw new InvalidArgumentException("composer.json config.platform.php {$platform} is PHP {$minor}; the kit builds PHP ".self::listed(self::SupportedPhp).'.'.self::PhpHint);
            }

            foreach ($requirements as $requirement) {
                if (! $requirement['parsed']->allowsMinor((int) $match[1], (int) $match[2])) {
                    throw new InvalidArgumentException("composer.json config.platform.php {$platform} does not meet {$requirement['label']} '{$requirement['constraint']}'.".self::PhpHint);
                }
            }

            return ['version' => $minor, 'source' => "composer.json config.platform.php {$platform}"];
        }

        if ($requirements !== []) {
            $excluded = [];

            foreach (self::SupportedPhp as $minor) {
                [$major, $minorNumber] = array_map('intval', explode('.', $minor));
                $blocker = null;

                foreach ($requirements as $requirement) {
                    if (! $requirement['parsed']->allowsMinor($major, $minorNumber)) {
                        $blocker = $requirement;
                        break;
                    }
                }

                if ($blocker === null) {
                    $source = match (true) {
                        $root !== null && $fromLock => "composer.json require.php {$root} and composer.lock",
                        $root !== null => "composer.json require.php {$root}",
                        default => 'composer.lock',
                    };

                    return ['version' => $minor, 'source' => $source];
                }

                $excluded[] = ($excluded === [] ? "{$minor} is excluded by " : "{$minor} by ")."{$blocker['label']} '{$blocker['constraint']}'";
            }

            throw new InvalidArgumentException('No PHP the kit builds meets every requirement: '.implode('; ', $excluded).'.'.self::PhpHint);
        }

        if (preg_match('/^(\d+)\.(\d+)/', $running, $match) === 1 && in_array($match[1].'.'.$match[2], self::SupportedPhp, true)) {
            return ['version' => $match[1].'.'.$match[2], 'source' => "the running PHP {$running}; composer.json has no PHP requirement"];
        }

        throw new InvalidArgumentException("composer.json and composer.lock have no PHP requirement, and the running PHP {$running} is not one the kit builds (".self::listed(self::SupportedPhp).').'.self::PhpHint);
    }

    /**
     * Replaces the three placeholders; refuses any that remain.
     *
     * @throws RuntimeException
     */
    public static function render(string $contents, string $name, string $region, string $php): string
    {
        $rendered = strtr($contents, [
            self::NameToken => $name,
            self::RegionToken => $region,
            self::PhpToken => $php,
        ]);

        if (preg_match('/__AWSOPS_[A-Z_]*/', $rendered, $match) === 1) {
            throw new RuntimeException('Unrendered placeholder '.$match[0]);
        }

        return $rendered;
    }

    /**
     * "8.6", or "8.6, 8.7 and 8.8"
     *
     * @param  non-empty-list<string>  $all
     */
    private static function listed(array $all): string
    {
        $last = array_pop($all);

        return $all === [] ? $last : implode(', ', $all).' and '.$last;
    }
}
