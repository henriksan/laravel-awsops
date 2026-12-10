# Contributing

Thank you for helping improve laravel-awsops. Please read the
[Code of Conduct](CODE_OF_CONDUCT.md) before taking part, and report security problems
privately as described in the [security policy](SECURITY.md), never in a public issue.

## Development setup

You need PHP 8.3 or newer with the `sodium`, `pdo_sqlite`, `pdo_pgsql`, `zlib` and
`intl` extensions.

```bash
composer update
```

The NightOwl agent fork is a dev dependency installed from its VCS repository, declared
in `composer.json` with `"no-api": true`, so Composer clones it instead of calling the
GitHub API.

## Gates

Every pull request must pass the same gates as CI:

```bash
php -d memory_limit=1G vendor/bin/pest
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
php .github/scripts/check-docs.php
php .github/scripts/check-public-tree.php
```

- **PostgreSQL contract tests** (optional locally, run in CI): set `OPS_TEST_PGSQL_HOST`,
  `OPS_TEST_PGSQL_PORT`, `OPS_TEST_PGSQL_DATABASE`, `OPS_TEST_PGSQL_USERNAME` and
  `OPS_TEST_PGSQL_PASSWORD` to point the tests at a PostgreSQL server.
- **Terraform:** `terraform fmt -check -recursive`, `terraform test` and `tflint`, as in
  the `Terraform` job of `.github/workflows/ci.yml`.
- **Workflows:** actionlint over the scaffolded workflows, as in the `Workflow lint` job.

## Package rules

- No `App\` references under `src/`. Host apps plug in through `src/Contracts`.
- Agents never need Filament; only the console requires it.
- Every agent request is signed and scoped.
- No endpoint returns env values, tokens or keys.
- Every write needs step-up authentication and is audited.
- Telemetry is fail-open and queued: it never fails or slows the host request.
- Migrations are additive, and table names are configurable.
- Terraform keeps exactly one NAT gateway by default and never wipes a database.

## Pull requests

- Add tests with every change, an entry under `## [Unreleased]` in `CHANGELOG.md`, and
  update the docs.
- Use no real hostnames, account ids or addresses. Hosts are `.test` or `example.com`;
  the only AWS account ids are `123456789012`, and `111111111111` when a second account
  is needed.
- Build token-shaped and key-shaped test values at runtime (for example by
  concatenation), because `check-public-tree.php` scans `tests/` too.

## Screenshots

The images in `docs/images` come from the workbench demo:

```bash
php workbench/screenshots.php
```

Review every image by eye before committing it.

## Versioning

laravel-awsops follows [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html).

While the version is 0.x:

- a minor release (0.y.0) may break compatibility. Every break is listed in
  `CHANGELOG.md`, with upgrade steps in `docs/upgrading.md`;
- a patch release (0.y.z) has only backwards-compatible fixes;
- security fixes go to the latest minor only.

The public API covered by this policy:

- config keys and `OPS_*` environment variables;
- the interfaces in `src/Contracts`;
- artisan command names and options;
- the agent HTTP API v1 and its signature format;
- migrations and table names;
- Terraform module variables and outputs;
- the output of the scaffold.

Run the console and every agent on the same 0.y minor.

From 1.0.0, standard SemVer applies.
