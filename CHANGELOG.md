# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
While the version is 0.x, a minor release may break; see the versioning policy in
[CONTRIBUTING.md](CONTRIBUTING.md#versioning).

## [Unreleased]

## [0.3.2] - 2026-12-30

### Security

- Livewire older than 4.4.14 is refused (a Composer `conflict`): Livewire 4.3.2 to 4.4.13, which
  Filament brings in, allows remote code execution through paginated components
  ([GHSA-cj62-77f8-5j8p](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p)).
  An app with an older Livewire updates with
  `composer update henriksan/laravel-awsops livewire/livewire "symfony/*" -W`.

### Fixed

- Laravel 13.50 and newer: Artisan commands and tests no longer fail with "Call to private method
  OpsServiceProvider::bootConsole()". Laravel now calls a provider's method of that name itself.

## [0.3.1] - 2026-12-27

### Added

- Queues: the agent splits each queue into waiting, delayed and running jobs and the oldest waiting job's age (Laravel's pendingSize, delayedSize, reservedSize and creationTimeOfOldestPendingJob), and the console's Queues page shows them; `size` stays for older consoles, and the page shows dashes for an older agent.

## [0.3.0] - 2026-12-11

### Changed

- **Breaking:** PHP 8.6 or newer is required (`php ^8.6`); CI runs on PHP 8.6, and the AWS kit
  builds its image on PHP 8.6 (`--php` takes 8.6 or newer).
- **Breaking:** Laravel 13 only (`laravel/framework ^13.0`): Pest 5, which runs on PHP 8.6, needs
  Laravel 13's Symfony 8, so Laravel 12 can no longer be tested.
- **Breaking:** `filament/filament ^5` is a requirement of the package, no longer a suggestion:
  the ops console is a Filament panel.
- The requirements name GitHub: the AWS kit deploys through GitHub Actions (OIDC to AWS) and
  the console's Infra mode page starts a GitHub workflow with a GitHub token.
- Development: Pest 5 (PHPUnit 13), which runs on PHP 8.6.
- The AWS kit's image pins phpredis 6.4.0RC2: 6.3 does not compile on PHP 8.6.

### Fixed

- The agent answers a caller outside `ops.agent.allowed_ips` (a bare `404 Not Found`) and one
  over `ops.agent.rate_limit` (a bare `429 Too Many Requests`, with `Retry-After`) itself instead
  of throwing: with `APP_DEBUG` on, the app's error page carried a stack trace with its paths.

## [0.2.0] - 2026-12-10

### Added

- A **Settings** page in the console: the infra mode repository, workflow, ref and GitHub
  token, telemetry on/off, sample rates and `max_pending`, the APM connections and
  environments, and the agent's scopes, allowed IPs, rate limit and Artisan list, changed
  without a deploy. A saved value wins over `config/ops.php` and env; Reset brings the config
  value back. Every process applies a change within 10 seconds (a version stamp in
  `ops.settings.cache_store`); telemetry on/off applies after a restart. The GitHub token is
  write-only. Behind the new `settings` permission (`infra_ops.settings`), with a step-up and
  an audit entry (`settings.change`) for every change. See
  [docs/configuration.md](docs/configuration.md#settings-page).

### Changed

- Telemetry follows new sample rates and `max_pending` without a restart.
- Hosts grant the new `infra_ops.settings` ability to use the Settings page; see
  [docs/upgrading.md](docs/upgrading.md#01-to-02).

## [0.1.0] - 2026-12-04

The first release. Requires PHP ^8.3, `laravel/framework` ^12|^13 and `brick/math` 0.14.2 or
later; `ext-intl` is suggested for the console. Coming from the app-internal `infra-ops`
module? See [docs/upgrading.md](docs/upgrading.md#upgrading-from-the-infra-ops-module).

### Added

- Two roles, switched on separately: the **agent**, which needs no Filament, and the
  **console**, a Filament panel that watches many apps. Host apps plug in through the
  contracts in `LaravelAwsOps\Contracts`; operators, the settings store, integrations and the
  telemetry writer have defaults. The default settings store is the encrypted `ops_settings`
  table, which a rollback never removes. Migrations are additive and publishable, with
  configurable table names.
- Agent API: signed read and act routes, each behind a scope (`read`, `apm`, `act:queues`,
  `act:cache`, `act:artisan`, `act:apm`) capped by `ops.agent.scopes`. Keys with
  `php artisan ops:keys`; pairing with a one-time code (`ops:pair`, then Apps → Add app on
  the console), `ops:unpair`, and key rotation with at most two trusted console keys. See
  [docs/pairing.md](docs/pairing.md).
- Console pages: fleet and app switcher, nodes and health, logs and live tail, metrics (on the
  nodes, Aurora and Valkey pages), alarms, Aurora/Valkey, queues, costs, infra mode, a secrets
  editor, allow-listed artisan commands, the audit log, and the APM pages.
- Telemetry through the queue: Laravel Nightwatch records go as one batch per request, job or
  command onto a low-priority queue and are written to NightOwl's PostgreSQL database by a
  queued job, with no agent process. Off by default (`OPS_TELEMETRY_ENABLED`), fail-open
  (with a 5-second circuit when the queue is down), `instead` and `alongside` modes, two-layer
  sampling, scheduled NightOwl maintenance (`ops:telemetry:maintain`) and
  `php artisan ops:telemetry:status`. Delivery is at most once, except in the documented
  windows: claims guard queue retries, a commit fence stops NightOwl's own reconnect-and-retry
  after `COMMIT`, and `ambiguous` batches are counted, never retried. A rejected `COMMIT` whose
  outcome is unknown can still write a batch twice. See
  [docs/telemetry.md](docs/telemetry.md#delivery-guarantees).
- Application (APM) pages for every app in the console: a paired app's NightOwl data is read
  through its own agent (scope `apm`) in its own environments, never through the console's
  NightOwl database.
- Resolve, ignore and reopen an issue on any app (scope `act:apm`), with a fresh step-up and
  an audit entry on both the console and the app.
- `ops.apm.redact` (extra header and field names to mask) and `ops.apm.limits` (text, stack
  trace and response size caps) for the APM reads.
- Terraform module `terraform/modules/laravel-fargate-app`: a Laravel app on ECS Fargate (web
  and ops services from one image) with exactly one NAT gateway (its Elastic IP the static
  egress IP; an existing VPC must name its NAT, which is verified together with the app
  subnets' routes), Aurora PostgreSQL Serverless v2, RDS or an existing database that
  Terraform never deletes, optional Valkey cache and queue clusters, private encrypted S3
  buckets, one Secrets Manager secret, infra modes `minimal` … `max`, alarms, a GitHub OIDC
  deploy role (main only) and the console's read role. Its `ops_aws_app` output is the app's
  `ops.aws.apps` entry, and `security_posture` reports the house rules from the planned
  resources. Example root `terraform/examples/minimal` with a mocked plan test of one NAT,
  private buckets, encrypted storage, no public database and least-privilege task roles;
  fmt, validate, tflint and `terraform test` run in CI.
- `php artisan ops:aws:scaffold` (`--name`, `--region`, `--php`, `--force`) publishes the AWS
  Fargate kit into a host app: a FrankenPHP + Octane `Dockerfile`, `.dockerignore`, the
  `docker/` files (entrypoint, run-for-role, supervisord with the telemetry queue last,
  php.ini), an `aws/terraform` root on the packaged module (backend example, app and mode
  tfvars, `infra-modes.json`, a mocked house-rules test) and five workflows: `aws-build.yml`,
  `aws-deploy.yml`, `aws-artisan.yml`, `aws-infra.yml` and `aws-db-dump.yml`. The image's PHP
  is the lowest supported minor that the app's Composer requirements (composer.json and
  composer.lock) allow, or `config.platform.php`; requirements it cannot read stop the command
  with `--php` suggested. It never overwrites without `--force`. The deploy refuses any
  migration edited, renamed or deleted since the last commit whose migrations ran, with no
  override; the artisan workflow refuses wipe, rollback, seed and interactive commands,
  abbreviations included. Developer database dumps, encrypted to the developer's RSA key, are
  opt-in through the module's `db_dump_enabled`. `examples/fresh-app`, a new Laravel app
  scaffolded by the command, proves it in CI: it is re-scaffolded with no diff, its workflows
  pass actionlint, its image builds and answers `/up`, and its Terraform root passes fmt,
  validate, tflint and `terraform test`.
- Documentation: an index with agent and console installation, a configuration reference
  for every `ops.*` key and `OPS_*` variable, the security and threat model with its known
  limitations, pairing and key rotation, the AWS kit, upgrading from the `infra-ops` module,
  and a FAQ. Policies: [SECURITY.md](SECURITY.md) (private vulnerability reporting),
  [CONTRIBUTING.md](CONTRIBUTING.md) with the 0.x versioning policy, a code of conduct and
  issue forms.
- Public-tree checks in CI: no account ids other than the documented fakes, no access keys,
  private keys, tokens, addresses or home paths, no foreign licences, and every relative
  link, anchor and image in the docs resolves.

### Security

- Every agent request is signed (RFC 9421, Ed25519), scoped and replay-protected (`created`
  within 60 seconds, single-use nonce), and every answer is signed by the app.
- No endpoint returns environment values, tokens or keys; answers are swept for sensitive
  values before they are signed, and the sweep fails closed.
- Every console write needs a fresh step-up (TOTP or passkey) and is audited on both the
  console and the app, refused writes included.
- Everything is off by default: the agent, the console, telemetry and AWS writes.

The model, the threat model and the known limitations are in
[docs/security.md](docs/security.md).

[Unreleased]: https://github.com/henriksan/laravel-awsops/compare/v0.3.2...HEAD
[0.3.2]: https://github.com/henriksan/laravel-awsops/compare/v0.3.1...v0.3.2
[0.3.1]: https://github.com/henriksan/laravel-awsops/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/henriksan/laravel-awsops/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/henriksan/laravel-awsops/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/henriksan/laravel-awsops/releases/tag/v0.1.0
