# FAQ

Back to the [documentation index](README.md).

### Do I need the console?

No. Each part works on its own. The agent is only useful with a console somewhere to call it,
but [telemetry](telemetry.md) and the [AWS kit](aws.md) need neither role.

### Does the agent need Filament?

No. Only the console needs `filament/filament` and `aws/aws-sdk-php`. An app that runs only the
agent installs neither.

### Can the console read another AWS account?

Yes. Give the app's entry in `ops.aws.apps` a `role_arn` in the other account, and let the
console's task role assume it. The Terraform module's
[console read role](aws.md#the-console-read-role) is made for this: add the console's task role
to `console_read_trusted_role_arns`. Writes never go to another account: they go only to
`ops.aws.hosting_app`, with the console's own credentials.

### Does telemetry slow requests?

It is built not to. The request only adds its records to a batch in memory and pushes one job
onto the queue when it ends. Every step is fail-open: if the queue is down, the batch is dropped
and counted, and for 5 seconds the process does not try again. A queue that hangs costs up to
its timeouts, so give it short ones; see [Redis timeouts](telemetry.md#redis-timeouts).

### Can I use it without AWS?

Yes, for most of it. The agent, the fleet and Apps pages, the Application (APM) pages, Artisan,
and each app's own queue, cache and database readings work without AWS. The AWS pages (nodes,
logs, alarms, costs, secrets) and the Aurora and Valkey sections need `ops.aws.apps`. The console
still needs `aws/aws-sdk-php` installed.

### Why two console keys?

So a key can be replaced without downtime. During a [console key rotation](pairing.md#rotating-the-console-key)
each app trusts the old and the new key for a moment, then drops the old one. A third key is
never needed, so more than two makes the agent refuse every request: a stray key is treated as
a misconfiguration, not as more trust.

### How do I rotate keys?

The console key: **Apps → Rotate console key** on the console. An app's key:
`php artisan ops:keys --rotate` on the app, then pair it again on every console. Both are
described in [pairing and key rotation](pairing.md).

### What does 0.x mean for upgrades?

A minor release (0.1 → 0.2) may break things, a patch release (0.1.0 → 0.1.1) does not. Pin a
minor (`^0.1` allows only 0.1.x in Composer) and read the [CHANGELOG](../CHANGELOG.md) before
moving to the next. See [upgrading](upgrading.md#upgrading-between-0x-versions).

### Why is a member returning 401 authority?

The agent logs the reason for every `401` as one word at info level. `authority` means the
`Host` header the app received is empty or is not `OPS_AGENT_HOST`. Usually a reverse proxy or
load balancer rewrites `Host`: make it pass the original header, or set `OPS_AGENT_HOST` to the
host the app actually receives. See [Known limitations](security.md#known-limitations).

### Why is a member returning 401 time?

The request's `created` time is in the future or more than 60 seconds old. The console's clock
and the app's clock differ; run NTP on both.

### Where are the keys stored?

In the settings store (`ops_settings` by default), encrypted with `APP_KEY`. Commands and pages
only ever show the public key and its fingerprint.
