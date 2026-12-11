# The AWS kit

The package ships a Terraform module that runs one Laravel app on AWS Fargate, a command that
scaffolds a ready-to-apply root and five GitHub workflows into your app, and the console pages
that read and switch it.

It needs the app's repository on **GitHub**: the workflows build, deploy and change the
infrastructure through GitHub Actions, which reach AWS by OIDC (no AWS keys stored in GitHub),
and the console's Infra mode page starts the infra workflow with a GitHub token.

Back to the [documentation index](README.md).

- Module reference: [terraform/modules/laravel-fargate-app/README.md](../terraform/modules/laravel-fargate-app/README.md)
- A minimal root: [terraform/examples/minimal](../terraform/examples/minimal)
- A fresh Laravel app scaffolded by the command: [examples/fresh-app/README.md](../examples/fresh-app/README.md)

## Scaffolding

```bash
php artisan ops:aws:scaffold
php artisan ops:aws:scaffold --name=shop --region=eu-west-1 --php=8.6
```

The command is offered whatever roles are on. Its options:

- **`--name`**: the app name, 2 to 20 lowercase letters, digits and single hyphens, starting
  with a letter (default: `APP_NAME`, slugged).
- **`--region`**: the AWS region (default: `ops.aws.region`).
- **`--php`**: the image's PHP version as `major.minor`, at least 8.6. By default it is the
  lowest supported minor that `composer.json` and `composer.lock` allow, or
  `config.platform.php`. A requirement it cannot read stops the command and suggests `--php`.
- **`--force`**: overwrite files that exist.

It writes:

- `Dockerfile`, `.dockerignore` and `docker/` (entrypoint, `run-for-role.sh`,
  `supervisord.conf` with the telemetry queue last, `php.ini`): one image on FrankenPHP and
  Octane serving two roles, `CONTAINER_ROLE=web` and `CONTAINER_ROLE=ops`;
- `aws/terraform/`: a root on the packaged module, with `app.auto.tfvars`,
  `mode.auto.tfvars`, `infra-modes.json`, `backend.hcl.example` and a mocked house-rules test
  in `tests/plan.tftest.hcl`;
- `.github/workflows/`: the five workflows below.

It **never overwrites a file without `--force`**: existing files are skipped and named. It
refuses to write through a symlink or over a directory, and then writes nothing. It warns when
`laravel/octane` is not required, and ends with the next steps (fill `app.auto.tfvars`, the
state bucket and apply role, the first apply by hand, the app secret, and the repository
variables).

## House rules

The module keeps these whatever its inputs:

- The app's egress goes through **exactly one NAT gateway**, and its Elastic IP is the static
  egress IP. No variable or mode changes the count. An existing VPC must name its NAT, which is
  verified together with the app subnets' routes.
- **The database is never wiped:** deletion protection, a final snapshot, `prevent_destroy`
  and no `apply_immediately`. Terraform never deletes a database.
- **Buckets are private**, encrypted and TLS-only, and never force-destroyed.
- **No secret values in Terraform.** The app secret is filled outside Terraform.

The module's `security_posture` output reports these from the planned resources, and the
scaffolded test asserts them. The [module reference](../terraform/modules/laravel-fargate-app/README.md#house-rules)
has the full list.

## The workflows

Every workflow signs in to AWS with GitHub OIDC as a role that trusts only the `main` branch
(`repo:<owner>/<repo>:ref:refs/heads/main`). No job sets `environment:`, because that would
change the OIDC subject. Until its repository variables are set, a workflow skips its job.

| Workflow | Runs | Guards |
| --- | --- | --- |
| `aws-build.yml` | On every push to `main`, or by hand | Pushes the image tagged with the commit SHA only; no mutable tag such as `:latest`. Composer credentials are a BuildKit secret, never a layer. |
| `aws-deploy.yml` | After every successful build on `main`, or by hand | Runs the migrations in a one-off ops task first, then rolls both services onto the image pinned by digest, and checks that neither was rolled back. **Refuses any migration edited, renamed or deleted** since the last commit whose migrations ran; nothing turns this off. |
| `aws-artisan.yml` | By hand | Runs one `php artisan` command in a one-off task. Refuses commands that wipe, roll back or seed the database and interactive ones (`db`, `db:wipe`, `db:seed`, `migrate:fresh`, `migrate:reset`, `migrate:refresh`, `migrate:rollback`, `tinker`, `down`, `key:generate`), any abbreviation of them, and `--seed` or `--seeder`. |
| `aws-infra.yml` | On pushes to `main` that change `aws/terraform`, or by hand with a mode | Records a chosen mode in `mode.auto.tfvars` on `main`, then applies. Afterwards it rolls the services onto Terraform's latest task definitions, keeping each service's image and deploy commit. It never creates the state bucket or the apply role. |
| `aws-db-dump.yml` | By hand | See [developer database dumps](#developer-database-dumps). |

The module's deploy role never applies Terraform: a separate role you create once per account
does, used only by `aws-infra.yml`.

## Infra modes

`infra_mode` picks one of five sizes (`minimal`, `normal`, `baseline`, `production`, `max`)
from `infra-modes.json`: task CPU and memory, task counts, database and Valkey sizes. The
[module reference](../terraform/modules/laravel-fargate-app/README.md#infra-modes) lists every
value.

The console's **Infra mode** page shows the modes and the current one, and switches by
starting `aws-infra.yml` with the input `mode`. Set:

```dotenv
OPS_GITHUB_REPO=owner/repo
OPS_GITHUB_INFRA_WORKFLOW=aws-infra.yml
```

and store a fine-grained GitHub token, with **Actions read/write and Contents read** on that
repository only, under the settings-store key `infra_mode.github_token` (encrypted at rest).
For example, in `php artisan tinker`:

```php
app(LaravelAwsOps\Contracts\SettingsStore::class)->set('infra_mode.github_token', '...');
```

The token is not configuration and never appears in a message. Switching needs the `operate`
permission and a step-up, and is audited.

## Developer database dumps

Off by default. With `db_dump_enabled = true` in `aws/terraform/app.auto.tfvars`,
`aws-db-dump.yml` hands a developer an encrypted copy of the database:

- The developer makes an RSA key pair for each dump on their own computer and passes the
  public key to the workflow.
- A task runs `pg_dump`, encrypts the dump with a random AES-256 key, encrypts that key to the
  developer's public key, and uploads only the ciphertexts to a private bucket whose objects
  expire after one day.
- The run publishes two download links valid for 30 minutes. Only the holder of the private
  key can read the dump.

## The console read role

The module creates `<name>-console-read` (on by default), which grants exactly the console's
read operations. ECS services and tasks (this app's cluster), the starting and filtering of
log queries (the app's log groups and Container Insights), the database and the Valkey groups
are limited to this app. The other reads are **account-wide** (`Resource = "*"`), because most
of these APIs have no resource-level permissions: CloudWatch `GetMetricData`, `DescribeAlarms`
and `DescribeAlarmHistory` (every metric and alarm in the account), Cost Explorer
`GetCostAndUsage` and `GetCostForecast` (the whole account's cost), Application Auto Scaling
`Describe*`, and Logs `GetQueryResults` and `StopQuery`. A console you trust with this role,
including one in another account, can read all of those. It never grants `ecs:DescribeTaskDefinition` (it returns env values), Secrets Manager,
SSM parameters, KMS, `iam:PassRole` or any write.

- **Same account:** the app's ops task role may assume it.
- **Cross account:** a console in another account adds its own task role to the app's
  `console_read_trusted_role_arns`.

For example, an app in account `123456789012` watched by a console that runs in account
`111111111111`:

```hcl
module "app" {
  # ...
  console_read_trusted_role_arns = ["arn:aws:iam::111111111111:role/console-task"]
}
```

and in the console's `config/ops.php`:

```php
'shop' => [
    'role_arn' => 'arn:aws:iam::123456789012:role/shop-console-read',
    'cluster' => 'shop',
    // ...
],
```

The console's own task role also needs `sts:AssumeRole` on that ARN. The trust requires the
session name `laravel-awsops-*`, which is what the console uses; there is no external id.

### Console mapping

The module's `ops_aws_app` output is the app's entry in exactly the `ops.aws.apps.<name>` shape
(see the [per-app keys](configuration.md#per-app-aws-keys)), and `ops_registry` holds the
fields for **Apps → Add app**. Paste them into the console's config.
