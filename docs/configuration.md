# Configuration reference

Every key of `config/ops.php`, with its default and meaning. Publish the file with
`php artisan vendor:publish --tag=ops-config`. Each section of the file also explains itself
in its comment block.

Back to the [documentation index](README.md).

## Agent

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.agent.enabled` | `false` (`OPS_AGENT_ENABLED`) | Turns the agent role on. |
| `ops.agent.scopes` | `[]` | This agent's cap on what any console key may do: `read`, `apm`, `act:queues`, `act:cache`, `act:artisan`, `act:apm`. A key gets the scopes it was granted that are also listed here. Empty grants nothing, so every read and act route, health included, is refused; pairing and a paired key's own rotate, retire and unpair routes check no scope and stay open. |
| `ops.agent.consoles` | `[]` | Console keys pinned in the config, at most two together with the paired keys: `['public_key' => '<base64>', 'scopes' => ['read']]`. See [pairing](pairing.md#pinning-a-console-key-in-the-config). |
| `ops.agent.host` | `null` (`OPS_AGENT_HOST`) | Binds the agent routes to this one host (empty: any host). Recommended; see [security](security.md#known-limitations). |
| `ops.agent.allowed_ips` | `[]` | IPs or CIDRs that may reach the agent (empty: any). Others get a 404. |
| `ops.agent.rate_limit` | `300` | Requests per minute per client IP. |
| `ops.agent.cache_store` | `null` (`OPS_AGENT_CACHE_STORE`) | Holds nonces, pairing claims and schedule runs. It must be shared by every instance; Redis on Fargate (empty: the default store). |
| `ops.agent.queues.connection` | `null` | The queue connection whose depth the agent reports (empty: `queue.default`). |
| `ops.agent.queues.names` | `[]` | The queue names reported (empty: that connection's own queue). |
| `ops.agent.deploy_commit` | `null` (`OPS_DEPLOY_COMMIT`) | The deployed git SHA, 7 to 40 hex characters; anything else is ignored. |
| `ops.agent.artisan.allowed` | `about`, `migrate:status`, `queue:failed`, `schedule:list` | The exact command names a console may run here. Destructive and never-ending commands are refused even when listed. |

## Console

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.console.enabled` | `false` (`OPS_CONSOLE_ENABLED`) | Turns the console role on. Needs `filament/filament` and `aws/aws-sdk-php`. |
| `ops.console.domain` | `null` (`OPS_CONSOLE_DOMAIN`) | A host that serves the console and nothing else, with its own sign-in page (empty: the app's hosts). |
| `ops.console.path` | `ops` (`OPS_CONSOLE_PATH`) | The panel's path. |
| `ops.console.app` | `null` (`OPS_CONSOLE_APP`) | The id of the `ops.aws.apps` entry the pages show first (empty: the first configured app). |
| `ops.console.mfa.session_minutes` | `480` | How long one second-factor check (TOTP or passkey) opens the console in a session. |
| `ops.console.artisan.allowed` | `about`, `migrate:status`, `queue:failed`, `schedule:list` | The exact command names the Artisan page may run on the console's own app (no patterns). |
| `ops.console.permissions.view` | `infra_ops.view` | Gate ability for opening the console and every read page. |
| `ops.console.permissions.operate` | `infra_ops.operate` | Gate ability for the operational writes. |
| `ops.console.permissions.artisan` | `infra_ops.artisan` | Gate ability for the Artisan page. |
| `ops.console.permissions.secrets` | `infra_ops.secrets` | Gate ability for the Secrets page. |
| `ops.console.permissions.costs` | `infra_ops.costs` | Gate ability for the Costs page. |
| `ops.console.permissions.fleet` | `infra_ops.fleet` | Gate ability for adding, re-scoping and removing apps and rotating the console key. |
| `ops.console.permissions.settings` | `infra_ops.settings` | Gate ability for the Settings page. |

An empty or non-string ability name denies. See [install-console.md](install-console.md#operators-and-permissions).

## Fleet

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.fleet.timeout` | `2` | Seconds: the connect and the total timeout of every call to an app (0.1 to 30; pairing always waits 10). |
| `ops.fleet.read_retries` | `1` | Extra attempts for a read that could not connect or got an unsigned server error (0 to 3). Writes never retry. |
| `ops.fleet.breaker.failures` | `3` | Failed calls in a row (1 to 20) that open an app's circuit breaker. |
| `ops.fleet.breaker.cooldown_seconds` | `30` | How long an open breaker stops calls (1 to 3600) before one probe is let through. |
| `ops.fleet.cache_store` | `null` (`OPS_FLEET_CACHE_STORE`) | The cache store that keeps the breakers (empty: the default store). |

## Operators

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.operators.guard` | `null` (`OPS_OPERATORS_GUARD`) | The auth guard operators sign in with (empty: the app's default guard). |
| `ops.operators.model` | `null` | The operator model (empty: the guard provider's model). |

## Tables

Change these before running the migrations.

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.tables.settings` | `ops_settings` | Settings and secrets, encrypted with `APP_KEY`. |
| `ops.tables.audit` | `ops_audit` | The append-only audit log. |
| `ops.tables.artisan_runs` | `ops_artisan_runs` | The Artisan run history. |
| `ops.tables.apps` | `ops_apps` | The console's fleet registry: one row per paired app. |

## Telemetry

The `ops.telemetry` keys (`enabled`, `mode`, `connection`, `queue`, `max_pending`,
`max_batch_records`, `sampling.*`, `cache_store`, `claim_ttl` and `maintenance.*`) are
described in the telemetry guide's
[configuration reference](telemetry.md#configuration-reference).

## Secrets

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.secrets.sensitive_patterns` | `SECRET`, `PASSWORD`, `PASS`, `PWD`, `TOKEN`, `KEY`, `PRIVATE`, `CREDENTIAL`, `AUTH`, `SALT`, `SIGNATURE`, `DSN`, `WEBHOOK` | Name patterns that are masked: a name with a word part (split on `_`) containing one of them, case-insensitively, unless its last part is `ID`. A URL with credentials is masked whatever its name. The agent's answer sweep uses the same list. |

## AWS

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.aws.region` | `us-east-1` (`OPS_AWS_REGION`) | The AWS region. |
| `ops.aws.hosting_app` | `null` (`OPS_AWS_HOSTING_APP`) | The id of the app this console runs in: the only target of AWS writes, which use the console task's own credentials. No default. |
| `ops.aws.apps` | `[]` | The apps the AWS pages read, keyed by app id (lower-case letters, digits, `-` and `_`, at most 40 characters). See below. |

### Per-app AWS keys

Each entry of `ops.aws.apps.<id>`:

| Key | Meaning |
| --- | --- |
| `role_arn` | A role to assume for this app's reads (empty: the SDK's default chain). |
| `cluster` | The ECS cluster. |
| `services.<key>.label` | The service's label in the console. |
| `services.<key>.service` | The ECS service name. |
| `services.<key>.container` | The container name in the task. |
| `services.<key>.log_group` | Its awslogs group (empty: no logs). |
| `services.<key>.stream_prefix` | Its awslogs stream prefix. |
| `self_service` | The key of the service the console itself runs on; actions refuse it (empty: none). |
| `node_health.log_group` | Container Insights' performance log group (empty: `/aws/ecs/containerinsights/<cluster>/performance`). |
| `node_health.load_balancer` | The ALB's ARN suffix (`app/<name>/<id>`), for traffic per service (empty: no traffic). |
| `queues.<key>.label` | The queue group's label. |
| `queues.<key>.redis_connection` | The host's Redis connection the queues are read on. |
| `queues.<key>.redis_prefix` | The Redis key prefix of that connection. |
| `queues.<key>.queues` | The queue names. |
| `redis_groups.<key>.label` | The ElastiCache group's label. |
| `redis_groups.<key>.replication_group` | The ElastiCache replication group id. |
| `redis_groups.<key>.redis_connection` | The host's Redis connection for that group. |
| `redis_groups.<key>.memory_warning_percent` | Memory use that shows a warning. |
| `aurora_cluster` | The Aurora cluster id. |
| `alarm_prefixes` | CloudWatch alarm name prefixes shown for this app. |
| `cost_filters.tags` | Cost allocation tag => values (empty: the whole account). |
| `secrets.<key>.label` | The secret's label. |
| `secrets.<key>.secret` | The Secrets Manager secret id. Only the hosting app's secrets are ever read or written. |
| `secrets.<key>.restart_service` | The key of the service to restart after a change (empty: none). |
| `secrets.<key>.note` | A hint shown with it (empty: none). |

The Terraform module's `ops_aws_app` output is an entry in exactly this shape; see
[the AWS kit](aws.md#console-mapping). An example:

```php
'apps' => [
    'shop' => [
        'role_arn' => env('OPS_AWS_SHOP_ROLE_ARN'),
        'cluster' => 'shop',
        'services' => [
            'web' => ['label' => 'Web', 'service' => 'shop-web', 'container' => 'web',
                      'log_group' => '/ecs/shop', 'stream_prefix' => 'web/'],
        ],
        'node_health' => ['load_balancer' => 'app/shop/0123456789abcdef'],
        'queues' => [
            'web' => ['label' => 'Web', 'redis_connection' => 'default',
                      'redis_prefix' => 'shop_database_', 'queues' => ['default']],
        ],
        'redis_groups' => [
            'cache' => ['label' => 'Valkey', 'replication_group' => 'shop-redis',
                        'redis_connection' => 'default', 'memory_warning_percent' => 75],
        ],
        'aurora_cluster' => 'shop-aurora',
        'alarm_prefixes' => ['shop-ops-'],
        'cost_filters' => ['tags' => ['Project' => ['shop']]],
        'secrets' => [
            'settings' => ['label' => 'App settings', 'secret' => 'shop/settings',
                           'restart_service' => 'web', 'note' => null],
        ],
    ],
],
```

## Costs

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.costs.cache_hours` | `6` | How long a successful Cost Explorer read is cached, per app and filter. |
| `ops.costs.refresh_minutes` | `10` | How long a failed read is cached, and the least time between manual refreshes. Cost Explorer bills every request (USD 0.01). |

## Infra mode

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.infra_mode.github.api_url` | `https://api.github.com` (`OPS_GITHUB_API_URL`) | The GitHub API; must be https. |
| `ops.infra_mode.github.repo` | `null` (`OPS_GITHUB_REPO`) | `owner/repo` holding the Terraform root. Without it the page says it is not configured. |
| `ops.infra_mode.github.ref` | `main` (`OPS_GITHUB_REF`) | The branch the files are read from. |
| `ops.infra_mode.github.workflow` | `null` (`OPS_GITHUB_INFRA_WORKFLOW`) | The workflow started with input `mode`, for example `aws-infra.yml`. |
| `ops.infra_mode.github.modes_path` | `aws/terraform/infra-modes.json` | The mode definitions. |
| `ops.infra_mode.github.mode_path` | `aws/terraform/mode.auto.tfvars` | The current mode. |

The GitHub token is not configuration: it is the settings-store key `infra_mode.github_token`
(encrypted at rest), set on the [Settings page](#settings-page). See [the AWS kit](aws.md#infra-modes).

## APM

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.apm.connection` | `null` (`OPS_APM_CONNECTION`) | A database connection to NightOwl's tables with a SELECT-only login (empty: APM is not configured). |
| `ops.apm.write_connection` | `null` (`OPS_APM_WRITE_CONNECTION`) | Used only to resolve, ignore or reopen an issue (empty: no status buttons). |
| `ops.apm.environments` | `[]` | The NightOwl environment names the pickers offer, and what this app's agent offers (empty: `app.env`). |
| `ops.apm.redact.headers` | `[]` | Extra header names to mask in APM text. |
| `ops.apm.redact.fields` | `[]` | Extra field names to mask in APM text. |
| `ops.apm.limits.text` | `2000` | Characters per text field (200 to 20,000). |
| `ops.apm.limits.stack_trace` | `32768` | Characters of a stack trace (1,024 to 262,144). |
| `ops.apm.limits.response_bytes` | `1048576` | Bytes of one JSON-encoded answer (64 KiB to 8 MiB); above it a read is refused and a timeline is cut. |

## Settings page

The console's **Settings** page changes these keys without a deploy: the infra mode
repository, workflow and ref (and the GitHub token), telemetry on/off, its sample rates and
`max_pending`, the APM read and write connections and environments, and the agent's
scopes, allowed IPs, rate limit and Artisan list. A value saved there **wins over
`config/ops.php` and its env variables**; **Reset** brings the config value back.

- Values are kept in the settings store (key `settings.overrides`, encrypted at rest) and laid
  over the config at boot and at the start of every request, queued job and console command.
  Every process picks a change up within 10 seconds, through a version stamp in
  `ops.settings.cache_store`, which every instance must share. Without saved values this
  costs nothing but that stamp, read at most every 10 seconds.
- Telemetry on/off applies after the app restarts (a deploy or a worker restart); everything
  else applies at once.
- The page needs the `settings` permission (`infra_ops.settings`); every change also needs a
  step-up and is audited (`settings.change`, with each key's old and new value; the token only
  as set or cleared).

| Key | Default | Meaning |
| --- | --- | --- |
| `ops.settings.cache_store` | `null` (`OPS_SETTINGS_CACHE_STORE`) | The cache store holding the version stamp (empty: the default store). |

## Environment variables

| Variable | Key |
| --- | --- |
| `OPS_AGENT_ENABLED` | `ops.agent.enabled` |
| `OPS_AGENT_HOST` | `ops.agent.host` |
| `OPS_AGENT_CACHE_STORE` | `ops.agent.cache_store` |
| `OPS_DEPLOY_COMMIT` | `ops.agent.deploy_commit` |
| `OPS_CONSOLE_ENABLED` | `ops.console.enabled` |
| `OPS_CONSOLE_DOMAIN` | `ops.console.domain` |
| `OPS_CONSOLE_PATH` | `ops.console.path` |
| `OPS_CONSOLE_APP` | `ops.console.app` |
| `OPS_FLEET_CACHE_STORE` | `ops.fleet.cache_store` |
| `OPS_OPERATORS_GUARD` | `ops.operators.guard` |
| `OPS_TELEMETRY_ENABLED` | `ops.telemetry.enabled` |
| `OPS_TELEMETRY_MODE` | `ops.telemetry.mode` |
| `OPS_TELEMETRY_CONNECTION` | `ops.telemetry.connection` |
| `OPS_TELEMETRY_QUEUE` | `ops.telemetry.queue` |
| `OPS_TELEMETRY_CACHE_STORE` | `ops.telemetry.cache_store` |
| `OPS_AWS_REGION` | `ops.aws.region` |
| `OPS_AWS_HOSTING_APP` | `ops.aws.hosting_app` |
| `OPS_GITHUB_API_URL` | `ops.infra_mode.github.api_url` |
| `OPS_GITHUB_REPO` | `ops.infra_mode.github.repo` |
| `OPS_GITHUB_REF` | `ops.infra_mode.github.ref` |
| `OPS_GITHUB_INFRA_WORKFLOW` | `ops.infra_mode.github.workflow` |
| `OPS_APM_CONNECTION` | `ops.apm.connection` |
| `OPS_APM_WRITE_CONNECTION` | `ops.apm.write_connection` |
| `OPS_SETTINGS_CACHE_STORE` | `ops.settings.cache_store` |

Every other key is set in `config/ops.php` itself. The scaffolded `aws-deploy.yml` workflow
sets `OPS_DEPLOY_COMMIT` on the services it deploys. `OPS_AWS_SHOP_ROLE_ARN` in the example
above is your own variable name, not one the package reads.
