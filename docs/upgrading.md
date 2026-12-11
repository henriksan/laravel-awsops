# Upgrading

Back to the [documentation index](README.md).

## Upgrading between 0.x versions

While the package is 0.x, a minor release (0.1 → 0.2) may break things; a patch release
(0.1.0 → 0.1.1) does not. Read the [CHANGELOG](../CHANGELOG.md) before every minor upgrade:
each breaking change is listed there with what to do. The policy is in
[CONTRIBUTING.md](../CONTRIBUTING.md#versioning).

After upgrading:

- run `php artisan vendor:publish --tag=ops-migrations` and `php artisan migrate`;
- compare your `config/ops.php` with the package's new one for added keys;
- if you scaffolded the AWS kit, run the `aws-infra.yml` workflow with mode `keep` to apply the
  module's changes.

### 0.2 to 0.3

- **PHP 8.6 and Laravel 13** are required. Move the app to both first; Composer refuses 0.3 on
  anything older.
- **Filament 5 is a requirement of the package**: `composer require` installs it, also in an app
  that runs only the agent. An app that required `filament/filament` itself keeps working.
- If you scaffolded the AWS kit: rebuild the image on PHP 8.6. Set `ARG PHP_VERSION=8.6` in your
  `Dockerfile` (or run `php artisan ops:aws:scaffold --force` and review the diff), and install
  `redis-6.4.0RC2` instead of `redis`: phpredis 6.3 does not compile on PHP 8.6. In
  `.github/workflows/aws-infra.yml`, set `php-version: '8.6'`.

### 0.1 to 0.2

- The console has a **Settings** page behind a new permission, `settings` (default ability
  `infra_ops.settings`). Grant it to whoever may change infra mode, telemetry, APM and agent
  limits; without it the page is hidden and nothing changes.
- A value saved on that page wins over `config/ops.php` and env. A host that keeps its
  settings in config and never uses the page sees no change.
- New key `ops.settings.cache_store` (`OPS_SETTINGS_CACHE_STORE`): add it to a published
  `config/ops.php` if the default cache store is not shared by every instance.

## Upgrading from the infra-ops module

This package was extracted from an app-internal `infra-ops` module. A host that ran that
module moves to the package as follows. The console's behaviour is the same unless noted
under [Behaviour changes](#behaviour-changes).

### Namespaces

`Modules\InfraOps\…` becomes `LaravelAwsOps\…`. The package registers itself
(`LaravelAwsOps\OpsServiceProvider`, auto-discovered); remove the module's provider. Views move
from the `infra-ops::` namespace to `ops::`.

### Configuration

`config/infra-ops.php` becomes `config/ops.php` (`php artisan vendor:publish --tag=ops-config`).
The module was the console only; the package splits the roles, so the module's keys move to
`ops.console`, and its single-app AWS keys move into one entry of `ops.aws.apps`:

| Module key | Package key |
| --- | --- |
| `infra-ops.enabled` | `ops.console.enabled` |
| `infra-ops.domain` | `ops.console.domain` |
| `infra-ops.mfa.session_minutes` | `ops.console.mfa.session_minutes` |
| `infra-ops.aws.region` | `ops.aws.region` |
| `infra-ops.cluster` | `ops.aws.apps.<id>.cluster` |
| `infra-ops.services`, `infra-ops.ecs_only_services`, `infra-ops.live_logs` | `ops.aws.apps.<id>.services` (`service`, `container`, `log_group`, `stream_prefix`) |
| `infra-ops.node_health.*` | `ops.aws.apps.<id>.node_health.*` |
| `infra-ops.database.cluster` | `ops.aws.apps.<id>.aurora_cluster` |
| `infra-ops.cache.*` | `ops.aws.apps.<id>.redis_groups.<key>.*` |
| `infra-ops.alarms.prefix` | `ops.aws.apps.<id>.alarm_prefixes` (a list) |
| `infra-ops.secrets` | `ops.aws.apps.<id>.secrets`, with `ops.aws.hosting_app` set to `<id>` |
| `infra-ops.secrets_sensitive_patterns` | `ops.secrets.sensitive_patterns` |
| `infra-ops.costs.*` | `ops.costs.*`, plus `ops.aws.apps.<id>.cost_filters.tags` |
| `infra-ops.github.*` | `ops.infra_mode.github.*` (`infra_workflow` is now `workflow`) |
| `infra-ops.apm.apps` | `ops.apm.environments` |
| `infra-ops.apm.connection`, `infra-ops.apm.database` | your own read-only connection in `config/database.php`, named in `ops.apm.connection` |

The module had built-in defaults for one stack. The package has none: set every AWS value
explicitly, and set `ops.aws.hosting_app` before AWS writes work.

### Environment variables

| Module variable | Package variable or key |
| --- | --- |
| `INFRA_OPS_ENABLED` | `OPS_CONSOLE_ENABLED` |
| `INFRA_OPS_DOMAIN` | `OPS_CONSOLE_DOMAIN` |
| `INFRA_OPS_MFA_SESSION_MINUTES` | `ops.console.mfa.session_minutes` (no variable) |
| `INFRA_OPS_AWS_REGION` | `OPS_AWS_REGION` |
| `INFRA_OPS_ECS_CLUSTER` | `ops.aws.apps.<id>.cluster` |
| `INFRA_OPS_<APP>_SERVICE`, `INFRA_OPS_<APP>_OPS_SERVICE` | `ops.aws.apps.<id>.services.<key>.service` |
| `INFRA_OPS_<APP>_LOG_GROUP` | `ops.aws.apps.<id>.services.<key>.log_group` |
| `INFRA_OPS_CONTAINER_INSIGHTS_LOG_GROUP` | `ops.aws.apps.<id>.node_health.log_group` |
| `INFRA_OPS_LOAD_BALANCER` | `ops.aws.apps.<id>.node_health.load_balancer` |
| `INFRA_OPS_AURORA_CLUSTER` | `ops.aws.apps.<id>.aurora_cluster` |
| `INFRA_OPS_REDIS_GROUP` | `ops.aws.apps.<id>.redis_groups.<key>.replication_group` |
| `INFRA_OPS_ALARM_PREFIX` | `ops.aws.apps.<id>.alarm_prefixes` |
| `INFRA_OPS_COSTS_CACHE_HOURS` | `ops.costs.cache_hours` (no variable) |
| `INFRA_OPS_COSTS_REFRESH_MINUTES` | `ops.costs.refresh_minutes` (no variable) |
| `INFRA_OPS_GITHUB_API_URL` | `OPS_GITHUB_API_URL` |
| `INFRA_OPS_GITHUB_REPO` | `OPS_GITHUB_REPO` |
| `INFRA_OPS_GITHUB_REF` | `OPS_GITHUB_REF` |
| `INFRA_OPS_GITHUB_INFRA_WORKFLOW` | `OPS_GITHUB_INFRA_WORKFLOW` |
| `INFRA_OPS_APM_APPS` | `ops.apm.environments` |

`<APP>` stands for each of the module's per-service variables. The module's own NightOwl
connection variables (`NIGHTOWL_DB_*`, `NIGHTOWL_RO_DB_*`) are no longer read by this package:
define the read-only connection yourself and set `OPS_APM_CONNECTION` to its name.

### Permissions

The module's permissions keep working: the defaults of `ops.console.permissions` are the
module's ability names, `infra_ops.view`, `infra_ops.operate`, `infra_ops.artisan`,
`infra_ops.secrets` and `infra_ops.costs`. One is new: `infra_ops.fleet`, for adding apps and
rotating the console key. Grant it, or map it to an ability of your own.

### Tables

Keep the module's rows by pointing the package at the module's tables before you migrate:

```php
'tables' => [
    'settings' => 'ops_settings',
    'audit' => 'infra_ops_audit',
    'artisan_runs' => 'infra_ops_artisan_runs',
    'apps' => 'ops_apps',
],
```

`ops.tables.audit` and `ops.tables.artisan_runs` then name `infra_ops_audit` and
`infra_ops_artisan_runs`. No data is moved. The package's migrations leave an existing table as
it is, so it must have the same layout. `ops_settings` and `ops_apps` are new.

### Host couplings

The module called the host app directly. The package asks through contracts in
`LaravelAwsOps\Contracts`, each with a default:

- `Operators`: who is signed in, the Gate abilities, and TOTP (default: your guard, your Gate,
  Fortify);
- `SettingsStore`: settings and secrets, encrypted in `ops_settings`;
- `PasskeyVerifier`: optional WebAuthn step-up (not bound by default);
- `Integrations`: links from your own admin UI to the console (default: none).

Bind your own implementation where the module used host classes, for example to keep your
existing passkeys.

### Telemetry

The module's apps sent Nightwatch records to a NightOwl agent process. The package can replace
that process: [telemetry through the queue](telemetry.md) writes the same records with your
queue workers. Switch it on per app with `OPS_TELEMETRY_ENABLED=true` and
`NIGHTOWL_ENABLED=false`, then stop the agent process.

### Behaviour changes

- The Application pages moved from `{path}/application…` to `{path}/{app}/application…`. Old
  links answer 404.
- APM text (URLs, SQL, log and exception messages, stack traces) is redacted and clipped on the
  console's own app too, as on every other app.
- Infra mode labels name the keys the package's own scaffold writes (`web_*`, `ops_*`,
  `rds_*` and the shared Aurora, Redis, NAT and proxy keys). Other keys are shown humanised.
