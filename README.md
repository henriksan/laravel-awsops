# laravel-awsops

Self-monitoring, a multi-app ops console, telemetry through the queue, and an AWS Fargate kit for Laravel.

> **Status:** 0.3.2 — 0.x minors may break, see the
> [versioning policy](CONTRIBUTING.md#versioning).

## Two roles

- **Agent** runs in every app. It answers signed requests from a console: health, queues, cache,
  database, schedule, Horizon and APM reads, and a few audited writes.
- **Console** is the ops panel that watches many apps: fleet, nodes, alarms, logs, costs,
  secrets, Artisan, infra mode and APM. It needs Filament 5 and the AWS SDK 3.

Both roles are off by default and are independent of each other.

## Screenshots

![The Fleet page: every paired app with its database and cache health, queue depth, failed jobs, last deploy and open alarms](docs/images/fleet.png)

![The Nodes page: ECS services with their tasks, traffic, latency and autoscaling, and each task's CPU and memory](docs/images/nodes.png)

![The Alarms page: CloudWatch alarms grouped by state, with their condition and reason](docs/images/alarms.png)

![The Infra mode page: the current mode, the step-up to switch, and the modes side by side](docs/images/infra-mode.png)

## Requirements

- PHP 8.6+ with `ext-sodium`
- Laravel 13
- Filament 5 (`filament/filament ^5`, installed with the package): the ops console is a Filament
  panel
- Livewire 4.4.14 or newer, which comes with Filament: older versions have a critical security
  hole, and Composer refuses them
- Console role: `aws/aws-sdk-php ^3` and `ext-intl`
- AWS: the app's repository on GitHub. The AWS kit deploys through GitHub Actions (OIDC to AWS,
  no stored AWS keys), and the console's Infra mode page switches modes by starting a GitHub
  workflow, with a fine-grained GitHub token (see [the AWS kit](docs/aws.md))
- Telemetry only: `laravel/nightwatch ^1.26` and `nightowl/agent 2.4.8`

## Installation

```bash
composer require henriksan/laravel-awsops
php artisan vendor:publish --tag=ops-config
php artisan vendor:publish --tag=ops-migrations
php artisan migrate
```

The migrations create `ops_settings`, `ops_audit`, `ops_artisan_runs` and `ops_apps` (the
names are configurable under `ops.tables`). If a table with that name already exists, it is
left as it is, so it must have the same layout.

Then switch on the role you need in `.env`:

```dotenv
OPS_AGENT_ENABLED=true
# or
OPS_CONSOLE_ENABLED=true
```

The [agent](docs/install-agent.md) and [console](docs/install-console.md) guides cover the
rest, and [pairing](docs/pairing.md) connects the two.

## Host contracts

The package talks to your app only through these contracts in `LaravelAwsOps\Contracts`. Each
has a default; bind your own implementation to replace it.

- `Operators`: who is signed in, what they may do, and TOTP. Default: your auth guard, your `Gate`, and Laravel Fortify for TOTP when it is installed.
- `SettingsStore`: settings and secrets, encrypted with `APP_KEY` in `ops_settings`.
- `PasskeyVerifier`: optional WebAuthn step-up. Not bound by default, so passkeys are not offered.
- `Integrations`: links from your own admin UI to the console. Default: does nothing.
- `TelemetryWriter`: writes one telemetry batch from the queued telemetry job. Default: NightOwl's `RecordWriter`.

Rolling back never removes `ops_settings` (it holds encrypted secrets); remove it by hand when
uninstalling. `migrate:fresh` and `db:wipe` still drop every table, so back up first.

## Telemetry

Telemetry sends each request, job and command's Laravel Nightwatch records as one batch
through your queue, and a queued job writes them to a NightOwl PostgreSQL database, so no
extra agent process is needed. It is off by default, never fails or slows a request, and is
independent of the two roles. Delivery is at most once, except in a few rare windows the guide
names. Setup, workers, delivery guarantees and the status check are in the
[telemetry guide](docs/telemetry.md).

## AWS kit

`php artisan ops:aws:scaffold` writes a Dockerfile, a Terraform root on the packaged
`laravel-fargate-app` module (exactly one NAT gateway, a database that is never wiped) and five
GitHub workflows into your app. See [the AWS kit](docs/aws.md).

## Security

- Everything is off by default.
- Agent requests are signed (RFC 9421, Ed25519), scoped and replay-protected, and every answer
  is signed by the app.
- No endpoint returns environment values, tokens or keys.
- Every write from the console needs a step-up and is audited on both the console and the app.

How it works, the threat model and the known limitations are in
[docs/security.md](docs/security.md). To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Documentation

The [documentation index](docs/README.md) lists every page:

- [Installing the agent](docs/install-agent.md)
- [Installing the console](docs/install-console.md)
- [Pairing and key rotation](docs/pairing.md)
- [Configuration reference](docs/configuration.md)
- [Security and threat model](docs/security.md)
- [Telemetry through the queue](docs/telemetry.md)
- [The AWS kit](docs/aws.md)
- [Upgrading](docs/upgrading.md)
- [FAQ](docs/faq.md)

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) and the [Code of Conduct](CODE_OF_CONDUCT.md). Changes
are listed in the [CHANGELOG](CHANGELOG.md).

## Licence

MIT. See [LICENSE](LICENSE).
