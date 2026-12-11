# Installing the console

The console role serves the multi-app ops panel: fleet overview, nodes, alarms, logs, queues,
cache, database, costs, secrets, Artisan, infra mode and the Application (APM) pages. It reads
AWS directly and talks to every other app through that app's agent.

Back to the [documentation index](README.md).

## Requirements

- Everything the [agent](install-agent.md#requirements) needs (PHP 8.6+, `ext-sodium`,
  Laravel 13, Filament 5).
- `aws/aws-sdk-php ^3`. With the console on and it missing, the app refuses to boot and names
  the missing package.
- For the AWS pages that change infrastructure: the app's repository on GitHub, with the AWS
  kit's workflows and a GitHub token for Infra mode ([the AWS kit](aws.md)).
- `ext-intl`, for metric formatting on the AWS pages.
- Optional: `laravel/fortify` for TOTP through the default `Operators` implementation.

```bash
composer require henriksan/laravel-awsops aws/aws-sdk-php:^3
php artisan vendor:publish --tag=ops-config
php artisan vendor:publish --tag=ops-migrations
php artisan migrate
```

## Switch it on

```dotenv
OPS_CONSOLE_ENABLED=true
OPS_CONSOLE_DOMAIN=ops.example.com
OPS_CONSOLE_PATH=ops
OPS_CONSOLE_APP=shop
```

- **`OPS_CONSOLE_ENABLED`** turns the role on.
- **`OPS_CONSOLE_DOMAIN`** serves the console on a host of its own (empty: the app's own
  hosts). With a domain, that host serves the console and nothing else, and the console has
  its own email-and-password sign-in page, open only to users with the `view` permission.
  Without one, operators sign in through your app as usual.
- **`OPS_CONSOLE_PATH`** is the panel's path (default `ops`).
- **`OPS_CONSOLE_APP`** is the id of the `ops.aws.apps` entry the AWS pages show first (empty:
  the first configured app).

## Operators and permissions

The console asks the `Operators` contract who is signed in, what they may do and whether a
TOTP code is right. The default implementation uses:

- your auth guard (`ops.operators.guard`, default: the app's default guard) and that guard
  provider's model (`ops.operators.model`);
- your `Gate`, for the abilities below;
- Laravel Fortify's TOTP, when it is installed: the user's `two_factor_secret` and
  `two_factor_confirmed_at` columns.

Each console permission maps to a Gate ability name in `ops.console.permissions`. The defaults
are `infra_ops.*`; rename them to your own abilities. An empty or non-string name denies.

| Permission | Default ability | Allows |
| --- | --- | --- |
| `view` | `infra_ops.view` | Opening the console and every read page |
| `operate` | `infra_ops.operate` | Nodes actions, queue and cache writes, Horizon writes, infra mode switches, APM issue status |
| `artisan` | `infra_ops.artisan` | The Artisan page |
| `secrets` | `infra_ops.secrets` | The Secrets page: reading and changing the hosting app's secrets (restarting a service after a change also needs `operate`) |
| `costs` | `infra_ops.costs` | The Costs page |
| `fleet` | `infra_ops.fleet` | Adding, re-scoping and removing apps, and rotating the console key |
| `settings` | `infra_ops.settings` | The Settings page: infra mode (and its GitHub token), telemetry, APM and agent limits, which win over `config/ops.php` |

Grant `fleet` to someone before anyone can pair an app.

### Second factor and step-up

- Every console request needs a second-factor check in this session: a TOTP code or, when a
  `PasskeyVerifier` is bound, a passkey. An operator with neither is refused. One check lasts
  `ops.console.mfa.session_minutes` (default 480).
- Every write also needs a **step-up**: a TOTP code or passkey from the last five minutes, by
  the same operator, in the same session. A password or a recovery code never counts.
- `PasskeyVerifier` is optional and not bound by default, so passkeys are not offered until
  you bind your own WebAuthn implementation.

To replace any of this, bind your own `LaravelAwsOps\Contracts\Operators` or
`LaravelAwsOps\Contracts\PasskeyVerifier` in a service provider.

## The console's own app ("self")

The console always lists the app it runs in as `self`. It reads and acts on it in-process,
through the same code the agent endpoints run, so `self` needs no pairing and no agent role.
Its Artisan page uses `ops.console.artisan.allowed` (read-only by default).

## AWS

The AWS pages read the apps in `ops.aws.apps` (see the
[per-app keys](configuration.md#per-app-aws-keys)).

- **Credentials** come from the AWS SDK's default chain: the task role on ECS. An app's
  `role_arn` names a role the console assumes for that app's reads instead. The
  [read role](aws.md#the-console-read-role) the Terraform module creates is made for this.
- **`OPS_AWS_REGION`** (default `us-east-1`) is the region.
- **`OPS_AWS_HOSTING_APP`** is the id of the app this console runs in. It is the only target
  of AWS writes (Nodes actions and Secrets), which run with the console task's own
  credentials, never with any app's `role_arn`. It has no default and is never derived from
  `OPS_CONSOLE_APP` or from the first app. Without it, AWS writes are off.

## Adding apps

Open **Apps → Add app**, enter the app's key, name, environment, base URL and the code
`php artisan ops:pair` printed on that app, and choose the scopes this console may use there.
The base URL must be `https`; plain `http` is allowed only in the `local` environment.
[Pairing](pairing.md) has the details.

The console calls each app with these limits (`ops.fleet`):

- **`timeout`**: seconds, both the connect and the total timeout of every call (default 2,
  from 0.1 to 30; pairing always waits 10).
- **`read_retries`**: extra attempts for a read that could not connect or got an unsigned
  server error (default 1, up to 3). Writes never retry.
- **`breaker`**: after `failures` failed calls in a row (default 3) the app is not called for
  `cooldown_seconds` (default 30); then one probe is let through. The breakers live in
  `ops.fleet.cache_store`. A broken store never breaks a page: the breaker then lets every
  call through.

## Infra mode and APM

- The **Infra mode** page needs `OPS_GITHUB_REPO` and `OPS_GITHUB_INFRA_WORKFLOW`, plus a
  GitHub token stored in the settings store; see [the AWS kit](aws.md#infra-modes).
- The **Application** pages read NightOwl's tables through `OPS_APM_CONNECTION`, a database
  connection you define with a SELECT-only login. A paired app's APM is read through that
  app's agent (scope `apm`); the console never connects to another app's database.
