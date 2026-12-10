<?php

declare(strict_types=1);

use LaravelAwsOps\GitHub\CurrentMode;
use LaravelAwsOps\Support\AwsKit;
use LaravelAwsOps\Tests\Support\AwsKitFiles;
use LaravelAwsOps\Tests\Support\PackageFiles;
use LaravelAwsOps\Tests\Support\WorkflowScripts as W;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

// Static ---------------------------------------------------------------------

it('parses all five workflows with the scaffold\'s tokens', function (): void {
    foreach (W::Workflows as $file) {
        $workflow = W::workflow($file);

        expect($workflow['name'] ?? null)->toBeString()->not->toBe('')
            ->and($workflow['env']['APP_NAME'] ?? null)->toBe('__AWSOPS_APP_NAME__')
            ->and($workflow['env']['AWS_REGION'] ?? null)->toBe('__AWSOPS_REGION__');

        expect(AwsKit::files()['.github/workflows/'.$file]['source'] ?? null)->toBe('stubs/aws/workflows/'.$file);
    }

    $targets = array_values(array_filter(array_keys(AwsKit::files()), static fn (string $t): bool => str_starts_with($t, '.github/workflows/')));

    expect($targets)->toBe(array_map(static fn (string $f): string => '.github/workflows/'.$f, W::Workflows));
});

it('never sets an environment on a job', function (): void {
    foreach (W::Workflows as $file) {
        foreach (W::jobs($file) as $name => $job) {
            expect($job)->not->toHaveKey('environment', "{$file} job {$name}");
        }
    }
});

it('assumes the deploy role for build, deploy, artisan and dump, and the Terraform role for infra', function (): void {
    foreach (W::Workflows as $file) {
        $role = $file === 'aws-infra.yml' ? 'AWS_TERRAFORM_ROLE_ARN' : 'AWS_DEPLOY_ROLE_ARN';

        expect(W::credentialsStep($file)['with']['role-to-assume'] ?? null)->toBe('${{ vars.'.$role.' }}', $file)
            ->and(W::credentialsStep($file)['with']['aws-region'] ?? null)->toBe('${{ env.AWS_REGION }}', $file);

        foreach (W::jobs($file) as $job) {
            expect((string) ($job['if'] ?? ''))->toContain("vars.{$role} != ''")
                ->and($job['runs-on'] ?? null)->toBe('ubuntu-latest');
        }
    }
});

it('asks only for the permissions each workflow uses', function (): void {
    foreach (W::Workflows as $file) {
        $permissions = W::workflow($file)['permissions'] ?? [];

        $expected = ['contents' => $file === 'aws-infra.yml' ? 'write' : 'read', 'id-token' => 'write'];

        if ($file === 'aws-infra.yml') {
            $expected['actions'] = 'write';
        }

        if ($file === 'aws-deploy.yml') {
            $expected['deployments'] = 'write';
        }

        ksort($expected);
        ksort($permissions);

        expect($permissions)->toBe($expected, $file);

        foreach (W::jobs($file) as $job) {
            expect($job)->not->toHaveKey('permissions');
        }
    }
});

it('passes inputs to scripts only through env', function (): void {
    foreach (W::Workflows as $file) {
        foreach (W::steps($file) as $step) {
            expect((string) ($step['run'] ?? ''))->not->toContain('${{', $file.' '.($step['id'] ?? $step['name'] ?? ''));
        }
    }
});

it('pins every action to a version', function (): void {
    foreach (W::Workflows as $file) {
        $uses = W::workflowUses($file);

        expect($uses)->not->toBeEmpty();

        foreach ($uses as $action) {
            expect($action)->toMatch('/@v\d+$/')
                ->and($action)->not->toMatch('/@(main|master|latest)$/');
        }
    }
});

it('holds no account id or role ARN', function (): void {
    $pattern = '/arn:aws:iam::|\b\d{12}\b/';

    foreach (W::Workflows as $file) {
        expect(preg_match($pattern, AwsKitFiles::stub('workflows/'.$file), $match))->toBe(0, $file.': '.($match[0] ?? ''));
    }

    expect(preg_match($pattern, 'role-to-assume: arn:aws:iam::'.str_repeat('4', 12).':role/x'))->toBe(1)
        ->and(preg_match($pattern, 'account '.str_repeat('4', 12)))->toBe(1);
});

it('deploys after the build, migrations first, then both services', function (): void {
    $deploy = W::workflow('aws-deploy.yml');

    expect($deploy['on']['workflow_run']['workflows'] ?? null)->toBe([W::workflow('aws-build.yml')['name']])
        ->and($deploy['on']['workflow_run']['types'] ?? null)->toBe(['completed'])
        ->and($deploy['on']['workflow_run']['branches'] ?? null)->toBe(['main']);

    $checkout = array_values(array_filter(W::steps('aws-deploy.yml'), static fn (array $s): bool => str_starts_with((string) ($s['uses'] ?? ''), 'actions/checkout@')));
    expect($checkout)->toHaveCount(1)
        ->and($checkout[0]['with']['fetch-depth'] ?? null)->toBe(0);

    $order = array_map(static fn (string $id): int => W::index('aws-deploy.yml', $id), ['deployed', 'migrations', 'register', 'migrate', 'record', 'rollout']);
    $sorted = $order;
    sort($sorted);
    expect($order)->toBe($sorted)->and(min($order))->toBeGreaterThanOrEqual(0)
        ->and(array_unique($order))->toHaveCount(6);

    $migrate = (string) W::step('aws-deploy.yml', 'migrate')['run'];
    expect($migrate)->toContain('"name":"ops"')
        ->toContain('"migrate","--force"')
        ->toContain('ops/ops/')
        ->toContain('migrate:status');

    $rollout = (string) W::step('aws-deploy.yml', 'rollout')['run'];
    expect($rollout)->toContain('$APP_NAME-web')
        ->toContain('$APP_NAME-ops')
        ->toContain('PRIMARY')
        ->toContain('rolloutState')
        ->toContain('COMPLETED')
        ->not->toContain('desired-count');

    expect((string) W::step('aws-deploy.yml', 'register')['run'])->toContain('--task-definition "$APP_NAME-$role"');

    $record = (string) W::step('aws-deploy.yml', 'record')['run'];
    expect($record)->toContain('/deployments"')
        ->toContain('$APP_NAME-migrations')
        ->toContain('required_contexts: []')
        ->and((string) W::step('aws-deploy.yml', 'deployed')['run'])->toContain('environment=$APP_NAME-migrations');
});

it('offers no way around the migration check', function (): void {
    foreach (W::Workflows as $file) {
        expect(stripos(AwsKitFiles::stub('workflows/'.$file), 'allow_migration'))->toBeFalse($file);
    }

    $deploy = W::workflow('aws-deploy.yml');

    expect(array_key_exists('workflow_dispatch', $deploy['on']))->toBeTrue()
        ->and($deploy['on']['workflow_dispatch']['inputs'] ?? null)->toBeEmpty();

    $migrations = W::step('aws-deploy.yml', 'migrations');
    expect(array_keys($migrations['env']))->toBe(['BASE', 'SHA']);

    foreach (['inputs', 'GITHUB_EVENT_NAME', 'ALLOW', '::warning::'] as $needle) {
        expect((string) $migrations['run'])->not->toContain($needle);
    }

    foreach (['image', 'deployed', 'migrations', 'register', 'migrate', 'record', 'rollout', 'verify'] as $id) {
        expect(W::step('aws-deploy.yml', $id)['if'] ?? null)->toBe(W::DeployGate, $id);
    }

    foreach (W::steps('aws-deploy.yml') as $step) {
        expect($step)->not->toHaveKey('continue-on-error');

        foreach (['always()', 'failure()', 'cancelled()'] as $function) {
            expect((string) ($step['if'] ?? ''))->not->toContain($function);
        }
    }

    foreach (W::jobs('aws-deploy.yml') as $job) {
        expect((string) $job['if'])->not->toContain('inputs.')
            ->and($job)->not->toHaveKey('continue-on-error');
    }
});

it('switches the mode the console asks for', function (): void {
    $infra = W::workflow('aws-infra.yml');
    $mode = $infra['on']['workflow_dispatch']['inputs']['mode'] ?? [];

    expect($mode['type'] ?? null)->toBe('string')
        ->and($mode['default'] ?? null)->toBe('keep')
        ->and($infra['on']['push']['paths'] ?? [])->toContain('aws/terraform/**');

    expect(W::index('aws-infra.yml', 'composer'))->toBeGreaterThanOrEqual(0)
        ->and(W::index('aws-infra.yml', 'composer'))->toBeLessThan(W::index('aws-infra.yml', 'init'));

    $ciTerraform = null;

    foreach (Yaml::parseFile(PackageFiles::path('.github/workflows/ci.yml'))['jobs']['terraform']['steps'] as $step) {
        if (str_starts_with((string) ($step['uses'] ?? ''), 'hashicorp/setup-terraform@')) {
            $ciTerraform = $step['with']['terraform_version'];
        }
    }

    $setup = array_values(array_filter(W::steps('aws-infra.yml'), static fn (array $s): bool => str_starts_with((string) ($s['uses'] ?? ''), 'hashicorp/setup-terraform@')));
    expect($ciTerraform)->not->toBeNull()
        ->and($setup[0]['with']['terraform_version'] ?? null)->toBe($ciTerraform);

    $init = W::step('aws-infra.yml', 'init');
    expect($init['env']['TF_STATE_BUCKET'] ?? null)->toBe('${{ vars.TF_STATE_BUCKET }}')
        ->and((string) $init['run'])->toContain('bucket=$TF_STATE_BUCKET')
        ->toContain('key=$APP_NAME/terraform.tfstate');

    expect((string) W::step('aws-infra.yml', 'switch')['run'])->toContain('gh workflow run aws-build.yml --ref main')
        ->and(AwsKit::files())->toHaveKey('.github/workflows/aws-build.yml');

    expect((string) W::step('aws-infra.yml', 'roll')['run'])->toContain('$APP_NAME-web')
        ->toContain('$APP_NAME-ops')
        ->toContain('OPS_DEPLOY_COMMIT');
});

it('writes the same mode line the scaffold ships', function (): void {
    preg_match("/printf '([^']*)' \"\\\$MODE\" > mode\\.auto\\.tfvars/", (string) W::step('aws-infra.yml', 'mode')['run'], $match);

    expect($match)->not->toBeEmpty()
        ->and(sprintf(str_replace('\n', "\n", $match[1]), 'minimal'))->toBe(AwsKitFiles::stub('terraform/mode.auto.tfvars'));
});

it('refuses wiping and rolling back commands by name', function (): void {
    preg_match('/^\s*refused="([^"]*)"/m', (string) W::step('aws-artisan.yml', 'command')['run'], $match);
    $refused = explode(' ', $match[1] ?? '');

    foreach (['db:wipe', 'migrate:fresh', 'migrate:reset', 'migrate:refresh', 'migrate:rollback', 'db:seed', 'tinker', 'down', 'key:generate', 'db'] as $command) {
        expect($refused)->toContain($command);
    }
});

it('dumps through the module\'s dump task and bucket', function (): void {
    $text = AwsKitFiles::stub('workflows/aws-db-dump.yml');

    expect($text)->toContain('$APP_NAME-db-dump"')
        ->toContain('name:"db-dump"')
        ->toContain('db-dump/db-dump/')
        ->toContain('$APP_NAME-db-dumps-');

    $module = (string) file_get_contents(PackageFiles::path('terraform/modules/laravel-fargate-app/db-dump.tf'));
    expect($module)->toContain('"${var.name}-db-dump"')
        ->toContain('"${var.name}-db-dumps-${local.account_id}"');

    preg_match_all('/--expires-in (\d+)/', $text, $expires);
    expect($expires[1])->not->toBeEmpty();

    foreach ($expires[1] as $seconds) {
        expect((int) $seconds)->toBeLessThanOrEqual(1800);
    }

    $upload = array_values(array_filter(W::steps('aws-db-dump.yml'), static fn (array $s): bool => str_starts_with((string) ($s['uses'] ?? ''), 'actions/upload-artifact@')));
    expect($upload[0]['with']['retention-days'] ?? null)->toBe(1);
});

it('builds into ECR by commit without a mutable tag', function (): void {
    $build = W::step('aws-build.yml', 'build')['with'];

    expect($build['push'])->toBeTrue()
        ->and($build['provenance'])->toBeFalse()
        ->and($build['tags'])->toEndWith(':${{ github.sha }}')
        ->toContain('${{ env.APP_NAME }}')
        ->not->toContain('latest')
        ->and($build['secrets'])->toContain('composer_auth=');
});

it('lints the scaffolded workflows in CI', function (): void {
    $job = Yaml::parseFile(PackageFiles::path('.github/workflows/ci.yml'))['jobs']['actionlint'] ?? [];
    $runs = implode("\n", array_map(static fn (array $s): string => (string) ($s['run'] ?? ''), $job['steps'] ?? []));

    expect($runs)->toContain('rhysd/actionlint:')
        ->toContain('stubs/aws/workflows/*.yml')
        ->toMatch('/rhysd\/actionlint:\d+\.\d+\.\d+/');
});

// Behavioural ------------------------------------------------------------------

it('refuses dangerous artisan commands, abbreviations included', function (string $arguments): void {
    W::needsShell();
    $result = W::checkArtisan($arguments);

    expect($result['code'])->toBe(1, $arguments)
        ->and($result['stderr'])->toContain('Refused')
        ->and($result['output'])->not->toHaveKey('json');
})->with([
    'db:wipe', 'migrate:fresh --force', 'm:fr', 'migrate:rollback --step=1', 'db:seed', 'db:w', 'tinker', 'tin',
    'down', 'key', 'key:generate', 'db', 'migrate --seed', 'migrate --seeder=UserSeeder',
]);

it('runs safe artisan commands', function (string $arguments): void {
    W::needsShell();
    $result = W::checkArtisan($arguments);

    expect($result['code'])->toBe(0, $arguments.': '.$result['stderr'])
        ->and($result['output'])->toHaveKey('json');
})->with(['migrate --force', 'cache:clear', 'about', 'migrate:status', 'queue:work --once', 'db:show']);

it('builds the argv as JSON without evaluating it', function (): void {
    W::needsShell();
    $result = W::checkArtisan('about --only=environment --x=$(id)');

    expect($result['code'])->toBe(0)
        ->and($result['output']['json'])->toBe('["php","artisan","about","--only=environment","--x=$(id)","--no-interaction"]')
        ->and($result['summary'])->toContain('### php artisan about');
});

it('refuses a bad name, a bad timeout or a branch', function (): void {
    W::needsShell();
    $bad = W::checkArtisan('$(id)');
    expect($bad['code'])->toBe(1)->and($bad['stderr'])->toContain('Not an artisan command name');

    foreach (['0', '341', 'abc'] as $timeout) {
        expect(W::checkArtisan('about', $timeout)['code'])->toBe(1, $timeout);
    }

    expect(W::checkArtisan('about', '60', 'refs/heads/feature')['code'])->toBe(1)
        ->and(W::checkArtisan('')['code'])->toBe(1)
        ->and(W::checkArtisan('about', '340')['code'])->toBe(0);
});

it('deploys new migrations and refuses edited ones', function (): void {
    W::needsShell();
    $cases = [
        'add' => [static fn (string $dir) => W::writeFile($dir.'/database/migrations/2025_02_01_000000_b.php', "<?php // b\n"), 0, 'only new files'],
        'modify' => [static fn (string $dir) => W::writeFile($dir.'/'.W::MigrationA, "<?php // a, edited\n"), 1, "M\t".W::MigrationA],
        'rename' => [static fn (string $dir) => W::git($dir, ['mv', W::MigrationA, 'database/migrations/2025_01_01_000000_renamed.php']), 1, '::error::'],
        'delete' => [static fn (string $dir) => unlink($dir.'/'.W::MigrationA), 1, '::error::'],
        'app only' => [static fn (string $dir) => W::writeFile($dir.'/app/X.php', "<?php // x2\n"), 0, 'only new files'],
    ];

    foreach ($cases as $name => [$change, $exit, $detail]) {
        [$dir, $base] = W::migrationsRepo();
        $change($dir);
        $sha = W::commit($dir);

        $result = W::checkMigrations($dir, $base, $sha);

        expect($result['code'])->toBe($exit, $name.': '.$result['stdout'].$result['stderr'])
            ->and($result['stdout'])->toContain($detail);

        if ($exit === 1) {
            expect($result['stdout'])->toContain('::error::');
        }

        W::remove($dir);
    }

    [$dir, $base] = W::migrationsRepo();
    $same = W::checkMigrations($dir, $base, $base);
    expect($same['code'])->toBe(0)->and($same['stdout'])->toContain('Redeploying');
    W::remove($dir);
});

it('refuses edited migrations on a manual dispatch too', function (): void {
    W::needsShell();
    $bypass = [
        'GITHUB_EVENT_NAME' => 'workflow_dispatch',
        'ALLOW' => 'true',
        'ALLOW_MIGRATION_CHANGES' => 'true',
        'INPUT_ALLOW_MIGRATION_CHANGES' => 'true',
    ];

    $changes = [
        'modify' => static fn (string $dir) => W::writeFile($dir.'/'.W::MigrationA, "<?php // a, edited\n"),
        'rename' => static fn (string $dir) => W::git($dir, ['mv', W::MigrationA, 'database/migrations/2025_01_01_000000_renamed.php']),
        'delete' => static fn (string $dir) => unlink($dir.'/'.W::MigrationA),
    ];

    foreach ($changes as $name => $change) {
        [$dir, $base] = W::migrationsRepo();
        $change($dir);
        $sha = W::commit($dir);

        $result = W::checkMigrations($dir, $base, $sha, $bypass);

        expect($result['code'])->toBe(1, $name)
            ->and($result['stdout'])->toContain('::error::')
            ->and($result['stdout'].$result['stderr'])->not->toContain('::warning::')
            ->and($result['stdout'])->not->toContain('only new files');

        W::remove($dir);
    }
});

it('compares by content whatever the history', function (): void {
    W::needsShell();
    // BASE on a divergent branch with the same migrations.
    [$dir] = W::migrationsRepo();
    W::git($dir, ['checkout', '--quiet', '-b', 'side']);
    W::writeFile($dir.'/app/X.php', "<?php // side\n");
    $base = W::commit($dir, 'side');
    W::git($dir, ['checkout', '--quiet', 'main']);
    W::writeFile($dir.'/app/Y.php', "<?php // main\n");
    $sha = W::commit($dir, 'main');
    expect(W::checkMigrations($dir, $base, $sha)['code'])->toBe(0);

    // The same, with a at SHA differing.
    W::writeFile($dir.'/'.W::MigrationA, "<?php // a, edited on main\n");
    $edited = W::commit($dir, 'edit');
    expect(W::checkMigrations($dir, $base, $edited)['code'])->toBe(1);
    W::remove($dir);

    // main rewound: SHA is an ancestor of BASE, which holds a migration SHA lacks.
    [$dir, $sha] = W::migrationsRepo();
    W::writeFile($dir.'/database/migrations/2025_02_01_000000_b.php', "<?php // b\n");
    $base = W::commit($dir, 'b');
    W::git($dir, ['reset', '--quiet', '--hard', $sha]);
    $result = W::checkMigrations($dir, $base, $sha);
    expect($result['code'])->toBe(1)
        ->and($result['stdout'])->toContain("D\tdatabase/migrations/2025_02_01_000000_b.php");
    W::remove($dir);
});

it('compares nothing on a first deploy, and refuses what it cannot compare', function (): void {
    W::needsShell();
    [$dir, $sha] = W::migrationsRepo();

    $first = W::checkMigrations($dir, '', $sha);
    expect($first['code'])->toBe(0)->and($first['stdout'])->toContain('::notice::');

    $missing = W::checkMigrations($dir, str_repeat('deadbeef', 5), $sha);
    expect($missing['code'])->toBe(1)
        ->and($missing['stdout'])->toContain('is not in this repository')
        ->toContain('git push origin');

    expect(W::checkMigrations($dir, 'abc', $sha)['code'])->toBe(1);

    W::remove($dir);
});

it('fetches a recorded commit that is on no local branch', function (bool $edited): void {
    W::needsShell();
    $root = W::tempDir('awsops-fetch-');
    W::git($root, ['init', '--quiet', '--bare', '-b', 'main', 'origin.git']);

    [$work] = W::migrationsRepo();
    W::git($work, ['remote', 'add', 'origin', $root.'/origin.git']);
    W::git($work, ['checkout', '--quiet', '-b', 'old']);
    W::writeFile($work.'/app/X.php', "<?php // old\n");
    $base = W::commit($work, 'old');
    W::git($work, ['checkout', '--quiet', 'main']);
    W::writeFile($work.'/database/migrations/2025_02_01_000000_b.php', "<?php // b\n");

    if ($edited) {
        W::writeFile($work.'/'.W::MigrationA, "<?php // a, edited\n");
    }

    $sha = W::commit($work, 'main');
    W::git($work, ['push', '--quiet', 'origin', 'main', 'old']);

    // --no-local: a local clone would copy every object, BASE included.
    W::git($root, ['clone', '--quiet', '--no-local', '--single-branch', '--branch', 'main', $root.'/origin.git', 'clone']);
    $clone = $root.'/clone';

    expect((new Process(['git', 'cat-file', '-e', $base.'^{commit}'], $clone))->run())->not->toBe(0);

    $result = W::checkMigrations($clone, $base, $sha);

    expect($result['code'])->toBe($edited ? 1 : 0, $result['stdout'].$result['stderr'])
        ->and((new Process(['git', 'cat-file', '-e', $base.'^{commit}'], $clone))->run())->toBe(0);

    W::remove($root);
    W::remove($work);
})->with(['unchanged' => false, 'edited' => true]);

it('checks every configured migrations path', function (): void {
    W::needsShell();
    [$dir] = W::migrationsRepo();
    W::writeFile($dir.'/modules/x/migrations/m.php', "<?php // m\n");
    $base = W::commit($dir, 'module');
    W::writeFile($dir.'/modules/x/migrations/m.php', "<?php // m, edited\n");
    $sha = W::commit($dir, 'edit');

    expect(W::checkMigrations($dir, $base, $sha, [], 'database/migrations modules/x/migrations')['code'])->toBe(1)
        ->and(W::checkMigrations($dir, $base, $sha)['code'])->toBe(0);

    W::remove($dir);
});

it('reads the baseline from the migrations record, then from the services', function (): void {
    W::needsShell();
    $sha1 = str_repeat('a1', 20);
    $sha2 = str_repeat('b2', 20);
    $env = ['APP_NAME' => 'shop', 'GITHUB_REPOSITORY' => 'acme/shop', 'GH_TOKEN' => 'x'];
    $deployed = static function (string $gh, string $aws) use ($env): array {
        $bin = W::fakeBin(['gh' => $gh, 'aws' => $aws]);
        $result = W::run('aws-deploy.yml', 'deployed', array_merge($env, ['PATH' => $bin.':'.getenv('PATH')]), W::tempDir('awsops-cwd-'));

        return [$result, W::calls($bin)];
    };

    // (a) the record exists
    [$result, $calls] = $deployed("echo {$sha1}", 'exit 99');
    expect($result['code'])->toBe(0)
        ->and($result['output']['base'] ?? null)->toBe($sha1)
        ->and($result['output']['source'] ?? null)->toBe('record')
        ->and($calls[0]['argv'])->toContain('gh api repos/acme/shop/deployments?environment=shop-migrations&per_page=1')
        ->and(array_filter($calls, static fn (array $c): bool => str_starts_with($c['argv'], 'aws ')))->toBe([]);

    // (b) no record; web runs a commit
    [$result] = $deployed('echo ""', <<<BASH
        case "\$*" in
          *describe-services*) echo "task-definition/shop-web:3" ;;
          *describe-task-definition*) echo {$sha2} ;;
        esac
        BASH);
    expect($result['code'])->toBe(0)
        ->and($result['output']['base'] ?? null)->toBe($sha2)
        ->and($result['output']['source'] ?? null)->toBe('services');

    // (c) nothing recorded anywhere
    [$result] = $deployed('echo ""', <<<'BASH'
        case "$*" in
          *describe-services*) echo "task-definition/shop-x:1" ;;
          *describe-task-definition*) echo None ;;
        esac
        BASH);
    expect($result['code'])->toBe(0)
        ->and($result['output']['base'] ?? null)->toBe('');

    // (d) the record cannot be read: fail closed
    [$result] = $deployed('exit 1', 'echo None');
    expect($result['code'])->not->toBe(0)
        ->and($result['output'])->not->toHaveKey('base');
});

it('records the migrated commit before the rollout', function (): void {
    W::needsShell();
    $sha = str_repeat('c3', 20);
    $env = ['APP_NAME' => 'shop', 'GITHUB_REPOSITORY' => 'acme/shop', 'GH_TOKEN' => 'x', 'SHA' => $sha];

    $bin = W::fakeBin(['gh' => <<<'BASH'
        case "$*" in
          *statuses*) echo '{}' ;;
          *) echo 42 ;;
        esac
        BASH]);
    $result = W::run('aws-deploy.yml', 'record', array_merge($env, ['PATH' => $bin.':'.getenv('PATH')]), W::tempDir('awsops-cwd-'));
    $calls = W::calls($bin);

    expect($result['code'])->toBe(0, $result['stdout'].$result['stderr'])
        ->and($calls)->toHaveCount(2)
        ->and($calls[0]['argv'])->toBe('gh api -X POST repos/acme/shop/deployments --input - --jq .id');

    $payload = json_decode((string) $calls[0]['stdin'], true);
    expect($payload['ref'])->toBe($sha)
        ->and($payload['environment'])->toBe('shop-migrations')
        ->and($payload['auto_merge'])->toBeFalse()
        ->and($payload['required_contexts'])->toBe([])
        ->and($calls[1]['argv'])->toContain('repos/acme/shop/deployments/42/statuses')
        ->toContain('state=success');

    $bin = W::fakeBin(['gh' => 'echo oops']);
    $failed = W::run('aws-deploy.yml', 'record', array_merge($env, ['PATH' => $bin.':'.getenv('PATH')]), W::tempDir('awsops-cwd-'));
    expect($failed['code'])->toBe(1)->and($failed['stdout'])->toContain('Could not record');
});

it('registers the new image and deploy commit on the role\'s container only', function (): void {
    W::needsShell();
    $program = (string) W::jobs('aws-deploy.yml')['deploy']['env']['TASKDEF_JQ'];
    $fixture = [
        'taskDefinitionArn' => 'arn:x:task-definition/shop-web:7',
        'family' => 'shop-web',
        'revision' => 7,
        'status' => 'ACTIVE',
        'requiresAttributes' => [['name' => 'x']],
        'compatibilities' => ['FARGATE'],
        'registeredAt' => '2026-01-01T00:00:00Z',
        'registeredBy' => 'someone',
        'cpu' => '512',
        'memory' => '1024',
        'executionRoleArn' => 'exec',
        'taskRoleArn' => 'task',
        'containerDefinitions' => [
            [
                'name' => 'web',
                'image' => 'repo/shop:latest',
                'environment' => [['name' => 'OPS_DEPLOY_COMMIT', 'value' => 'old'], ['name' => 'APP_ENV', 'value' => 'production']],
                'secrets' => [['name' => 'APP_KEY', 'valueFrom' => 'arn:secret']],
                'logConfiguration' => ['logDriver' => 'awslogs'],
            ],
            ['name' => 'log', 'image' => 'fluent:1', 'environment' => [['name' => 'OPS_DEPLOY_COMMIT', 'value' => 'old']]],
        ],
    ];

    $dir = W::tempDir('awsops-jq-');
    file_put_contents($dir.'/web.json', json_encode($fixture));
    $process = new Process(['jq', '--arg', 'role', 'web', '--arg', 'image', 'reg/shop@sha256:abc', '--arg', 'sha', 'NEWSHA', $program, $dir.'/web.json']);
    $process->mustRun();
    $next = json_decode($process->getOutput(), true);
    W::remove($dir);

    $web = $next['containerDefinitions'][0];
    $commits = array_values(array_filter($web['environment'], static fn (array $e): bool => $e['name'] === 'OPS_DEPLOY_COMMIT'));

    expect($web['image'])->toBe('reg/shop@sha256:abc')
        ->and($next['containerDefinitions'][1])->toBe($fixture['containerDefinitions'][1])
        ->and($commits)->toBe([['name' => 'OPS_DEPLOY_COMMIT', 'value' => 'NEWSHA']])
        ->and($web['environment'])->toContain(['name' => 'APP_ENV', 'value' => 'production'])
        ->and($web['secrets'])->toBe($fixture['containerDefinitions'][0]['secrets'])
        ->and($web['logConfiguration'])->toBe(['logDriver' => 'awslogs']);

    foreach (['taskDefinitionArn', 'revision', 'status', 'requiresAttributes', 'compatibilities', 'registeredAt', 'registeredBy'] as $key) {
        expect($next)->not->toHaveKey($key);
    }

    foreach (['family', 'cpu', 'memory', 'executionRoleArn', 'taskRoleArn'] as $key) {
        expect($next[$key])->toBe($fixture[$key]);
    }
});

it('switches to a mode in infra-modes.json', function (): void {
    W::needsShell();
    [$dir, $file] = W::modeRepo();

    $normal = W::switchMode($dir, 'normal');
    $mode = CurrentMode::fromTfvars((string) file_get_contents($file));

    expect($normal['code'])->toBe(0, $normal['stderr'])
        ->and($normal['output']['changed'] ?? null)->toBe('true')
        ->and($mode->mode)->toBe('normal')
        ->and($mode->overrides)->toBe([]);

    W::git($dir, ['checkout', '--quiet', '--', 'aws/terraform/mode.auto.tfvars']);

    $minimal = W::switchMode($dir, 'minimal');
    expect($minimal['code'])->toBe(0)
        ->and($minimal['output']['changed'] ?? null)->toBe('false');

    W::remove($dir);
});

it('refuses modes it does not know', function (): void {
    W::needsShell();
    [$dir, $file] = W::modeRepo();
    $original = (string) file_get_contents($file);

    foreach (['bogus', '_comment', "normal\"\nx = 1", 'Normal', '../x'] as $mode) {
        expect(W::switchMode($dir, $mode)['code'])->toBe(1, $mode)
            ->and((string) file_get_contents($file))->toBe($original);
    }

    foreach ([['normal', 'push'], ['keep', 'workflow_dispatch'], ['', 'workflow_dispatch']] as [$mode, $event]) {
        $result = W::switchMode($dir, $mode, $event);
        expect($result['code'])->toBe(0)
            ->and($result['output']['changed'] ?? null)->toBe('false')
            ->and((string) file_get_contents($file))->toBe($original);
    }

    expect(W::switchMode($dir, 'normal', 'workflow_dispatch', 'refs/heads/feature')['code'])->toBe(1)
        ->and((string) file_get_contents($file))->toBe($original);

    W::remove($dir);
});

it('accepts only an RSA public key of at least 3072 bits', function (): void {
    W::needsShell();
    $keys = W::tempDir('awsops-keys-');
    $check = static fn (string $key, string $ref = 'refs/heads/main'): array => W::run('aws-db-dump.yml', 'key', ['PUBLIC_KEY' => $key, 'GITHUB_REF' => $ref], W::tempDir('awsops-cwd-'));

    $rsa3072 = W::opensslKey($keys, ['-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:3072']);

    expect($check($rsa3072)['code'])->toBe(0)
        ->and($check(W::opensslKey($keys, ['-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:4096']))['code'])->toBe(0);

    $small = $check(W::opensslKey($keys, ['-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:2048']));
    expect($small['code'])->toBe(1)->and($small['stderr'])->toContain('at least 3072');

    expect($check(W::opensslKey($keys, ['-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256']))['code'])->toBe(1)
        ->and($check('not-base64!')['code'])->toBe(1)
        ->and($check(base64_encode('-----BEGIN PUBLIC KEY-----'))['code'])->toBe(1)
        ->and($check(W::opensslKey($keys, ['-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:3072'], false))['code'])->toBe(1)
        ->and($check(W::opensslKey($keys, ['-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:3072'], false))['stderr'])->toContain('holds a private key')
        ->and($check($rsa3072, 'refs/heads/x')['code'])->toBe(1);

    W::remove($keys);
});
