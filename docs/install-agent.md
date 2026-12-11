# Installing the agent

The agent role runs inside each app you want to watch. It answers signed requests from an ops
console: health, queues, cache, database, schedule, Horizon and APM reads, plus a few writes
(retry or forget a failed job, forget a cache key, run an allowed Artisan command, change an
APM issue's status). It needs no AWS SDK; Filament comes with the package, though the agent
opens no panel.

Back to the [documentation index](README.md).

## Requirements

- PHP 8.6 or later with `ext-sodium` (Ed25519 signatures).
- Filament 5, which the package installs with it (the agent itself does not open a panel).
- Laravel 13.
- A cache store shared by every instance of the app (Redis on Fargate), for nonces and pairing.

## Install

```bash
composer require henriksan/laravel-awsops
php artisan vendor:publish --tag=ops-config
php artisan vendor:publish --tag=ops-migrations
php artisan migrate
```

`ops-config` publishes `config/ops.php`. `ops-migrations` publishes the package's migrations;
the table names come from `ops.tables` (see the [configuration reference](configuration.md)),
so change them before you migrate if you need other names.

## Switch it on

```dotenv
OPS_AGENT_ENABLED=true
OPS_AGENT_HOST=app.example.com
OPS_AGENT_CACHE_STORE=redis
OPS_DEPLOY_COMMIT=0123abc
```

- **`OPS_AGENT_ENABLED`** turns the role on. While it is off the agent routes do not exist.
- **`OPS_AGENT_HOST`** binds the agent routes to that one host. It is optional, but
  recommended: without it the caller chooses the `Host` the signature covers (see
  [Known limitations](security.md#known-limitations)).
- **`OPS_AGENT_CACHE_STORE`** names the cache store that holds nonces, pairing claims and the
  last scheduled runs (empty: the default store). Every instance must share it, or a request
  replayed to another instance would be accepted there. On Fargate use Redis.
- **`OPS_DEPLOY_COMMIT`** is the deployed git SHA (7 to 40 hex characters; anything else is
  ignored). The console shows it.

Then set the rest in `config/ops.php`:

- **`ops.agent.scopes`** is this agent's cap on what any console key may do. The scopes are
  `read`, `apm`, `act:queues`, `act:cache`, `act:artisan` and `act:apm`. A console key gets
  the scopes it was granted that are also listed here. **Empty grants nothing**, so every
  read and act route, health included, is refused. Pairing and a paired key's own rotate,
  retire and unpair routes check no scope and stay open. Start with `['read']`.
- **`ops.agent.allowed_ips`**: IPs or CIDRs that may reach the agent (empty: any). Everyone
  else gets the same 404 as with the role off. Behind a load balancer, the host app's
  `TrustProxies` decides the client IP.
- **`ops.agent.rate_limit`**: requests per minute per client IP (default 300).
- **`ops.agent.queues`**: the queue connection (empty: `queue.default`) and the queue names
  whose depth the agent reports.
- **`ops.agent.artisan.allowed`**: the exact command names a console may run here. The
  default is read-only: `about`, `migrate:status`, `queue:failed`, `schedule:list`. Commands
  that wipe or roll back data, change the app key, take the app down or never end are refused
  even when listed.

## Create the key and pair

```bash
php artisan ops:keys
php artisan ops:pair
```

`ops:keys` creates this app's Ed25519 key pair (kept encrypted in `ops_settings`) and prints
the public key and fingerprint. `ops:pair` prints a one-time code; enter it on the console
under **Apps → Add app**. [Pairing and key rotation](pairing.md) explains both, and how to
pin a console key in the config instead.

## The agent routes

The routes live under `/ops-agent/v1/` (prefix `ops-agent`, names `ops.agent.v1.*`):

| Scope | Routes |
| --- | --- |
| `read` | `GET health`, `queues`, `cache`, `database`, `schedule`, `horizon`, `app` |
| `apm` | `GET apm/context`, `apm/overview`, `apm/requests`, `apm/routes/{hash}`, `apm/issues`, `apm/issues/{id}`, `apm/timeline/{trace}`, `apm/breakdown` |
| `act:apm` | `POST apm/issues/{id}/status` |
| `act:queues` | `POST queues/failed/{id}/retry`, `queues/failed/{id}/forget` |
| `act:cache` | `POST cache/forget` |
| `act:artisan` | `POST artisan`, `GET artisan/{run}` |
| a paired key, for itself only | `POST pairing/rotate`, `pairing/retire`, `pairing/unpair` |
| none: a one-time code | `POST pair` |

Every route needs a signed request from a trusted console key. There is no unsigned route.
Each answer is swept for this app's secret values and signed with this app's key. The
[security page](security.md) describes the checks.

## Without the console

An app that only runs the agent needs neither `filament/filament` nor `aws/aws-sdk-php`. Leave
`OPS_CONSOLE_ENABLED` off.
