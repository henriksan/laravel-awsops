<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Agent
    |--------------------------------------------------------------------------
    |
    | The agent role runs inside each monitored app and answers requests
    | from the ops console, signed with Ed25519 (RFC 9421). It is off by
    | default.
    |
    | scopes: this agent's cap on what any console key may do: read, apm,
    | act:queues, act:cache, act:artisan, act:apm (resolve, ignore or
    | reopen a NightOwl issue; needs apm.write_connection). A key gets the scopes it was
    | granted that are also listed here. Empty grants nothing, so every
    | read and act route, health included, is refused. Pairing (v1/pair)
    | and a paired key's own v1/pairing/rotate, retire and unpair check no
    | scope and stay open; turn the agent off to shut every console out.
    |
    | consoles: the trusted console keys, at most two (two allow a
    | rotation; with more, every request is refused). Each lists the
    | scopes that key was granted, for example:
    |
    |   ['public_key' => '<base64 from ops:keys on the console>', 'scopes' => ['read']],
    |
    | Consoles can also be paired: run `php artisan ops:pair` here, then
    | Apps → Add app on the console. Paired keys live in the SettingsStore
    | (agent.paired_consoles), not in this file. Config keys and paired
    | keys together count toward the limit of two. A paired console is
    | granted every scope, so `scopes` above decides what it may do here.
    | `php artisan ops:pair --list` shows them; `php artisan ops:unpair
    | <key id>` removes one. The pairing code is kept hashed in the
    | SettingsStore, and `cache_store` claims its single use.
    |
    | host: binds the agent routes to this one host (empty: any host).
    | allowed_ips: IPs or CIDRs that may reach the agent (empty: any).
    | Behind a load balancer the host's TrustProxies decides the client IP.
    | rate_limit: requests per minute per client IP.
    | cache_store: holds nonces and schedule runs; it must be shared by
    | every instance, Redis on Fargate (empty: the default store).
    | queues: the connection (empty: queue.default) and the queue names
    | whose depth the agent reports (empty: that connection's own queue).
    | deploy_commit: the deployed git SHA, 7-40 hex characters; anything
    | else is ignored.
    | artisan.allowed: the exact command names a console may run here,
    | under the same rules as console.artisan.allowed.
    |
    | Every agent answer is swept before it is signed: any value this app
    | holds under a sensitive config or env name (secrets.sensitive_patterns,
    | custom patterns included), credential URLs and the app key are
    | masked wherever they appear. It errs on the side of masking: a plain
    | value under a sensitive-looking name is masked too.
    |
    */

    'agent' => [
        'enabled' => filter_var(env('OPS_AGENT_ENABLED', false), FILTER_VALIDATE_BOOL),
        'scopes' => [],
        'consoles' => [],
        'host' => env('OPS_AGENT_HOST') ?: null,
        'allowed_ips' => [],
        'rate_limit' => 300,
        'cache_store' => env('OPS_AGENT_CACHE_STORE') ?: null,
        'queues' => ['connection' => null, 'names' => []],
        'deploy_commit' => env('OPS_DEPLOY_COMMIT') ?: null,
        'artisan' => [
            'allowed' => ['about', 'migrate:status', 'queue:failed', 'schedule:list'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Console
    |--------------------------------------------------------------------------
    |
    | The console role serves the multi-app ops console. It is off by
    | default and needs filament/filament and aws/aws-sdk-php; it refuses
    | to boot without them. Domain and path decide where it is served.
    |
    | Permissions map each console permission to a Gate ability name,
    | checked through the Operators contract. Rename them to match the
    | host's own abilities. A name that is empty or not a string denies.
    |
    | app: the id of the ops.aws app the pages show (empty: the first
    | configured app). mfa.session_minutes: how long one second-factor
    | check (TOTP or passkey) opens the console in a session.
    |
    | artisan.allowed: the exact command names the Artisan page may run
    | (no patterns). Commands that wipe or roll back data, change the app
    | key, take the app down or never end (ArtisanCommandLine::Refused) are
    | refused even when listed here. The default is read-only.
    |
    | permissions.fleet: adding, re-scoping and removing apps on the Apps
    | page and rotating the console key (each also needs a step-up). Grant
    | infra_ops.fleet (or rename it) before anyone can pair an app.
    | permissions.settings: the Settings page (infra mode, telemetry, APM and
    | agent limits); grant infra_ops.settings (or rename it) to use it.
    |
    */

    'console' => [
        'enabled' => filter_var(env('OPS_CONSOLE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'domain' => env('OPS_CONSOLE_DOMAIN') ?: null,
        'path' => env('OPS_CONSOLE_PATH') ?: 'ops',
        'app' => env('OPS_CONSOLE_APP') ?: null,
        'mfa' => [
            'session_minutes' => 480,
        ],
        'artisan' => [
            'allowed' => ['about', 'migrate:status', 'queue:failed', 'schedule:list'],
        ],
        'permissions' => [
            'view' => 'infra_ops.view',
            'operate' => 'infra_ops.operate',
            'artisan' => 'infra_ops.artisan',
            'secrets' => 'infra_ops.secrets',
            'costs' => 'infra_ops.costs',
            'fleet' => 'infra_ops.fleet',
            'settings' => 'infra_ops.settings',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fleet
    |--------------------------------------------------------------------------
    |
    | How the console calls the apps in its registry. timeout: seconds, both
    | the connect and the total timeout of every call to an app, reads and
    | acts (0.1 to 30; pairing always waits 10). read_retries: extra
    | attempts for a read that could not connect or got an unsigned server
    | error (0 to 3); acts never retry.
    |
    | breaker: one circuit breaker per app. After failures failed calls in a
    | row (1 to 20) the app is not called for cooldown_seconds (1 to 3600);
    | then exactly one probe is let through, and its answer closes or
    | re-opens it. cache_store: the cache store that keeps the breakers
    | (null: the default store). A broken store never breaks a page: the
    | breaker then lets every call through.
    |
    */

    'fleet' => [
        'timeout' => 2,
        'read_retries' => 1,
        'breaker' => [
            'failures' => 3,
            'cooldown_seconds' => 30,
        ],
        'cache_store' => env('OPS_FLEET_CACHE_STORE') ?: null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Operators
    |--------------------------------------------------------------------------
    |
    | Who may operate the console. The guard defaults to the app's default
    | guard, and the model to that guard provider's model. Abilities are
    | checked through the app's Gate.
    |
    */

    'operators' => [
        'guard' => env('OPS_OPERATORS_GUARD') ?: null,
        'model' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tables
    |--------------------------------------------------------------------------
    |
    | Names of the tables this package creates. Change them before running
    | the migrations. audit is the console's append-only audit log and
    | artisan_runs its Artisan run history; a host moving from the
    | platform's infra-ops module sets infra_ops_audit and
    | infra_ops_artisan_runs to keep its existing rows. apps is the
    | console's fleet registry: one row per paired app; this console itself
    | is shown as self and has no row.
    |
    */

    'tables' => [
        'settings' => 'ops_settings',
        'audit' => 'ops_audit',
        'artisan_runs' => 'ops_artisan_runs',
        'apps' => 'ops_apps',
    ],

    /*
    |--------------------------------------------------------------------------
    | Telemetry
    |--------------------------------------------------------------------------
    |
    | Telemetry through the queue. When enabled, each request, job, command
    | or scheduled task's Nightwatch records are pushed as one batch onto
    | the queue below (connection null: the app's default queue
    | connection; sync, deferred, background and null drivers are
    | refused) and a queue worker writes them to the NightOwl database.
    | Telemetry never fails or slows the host request: when the queue
    | holds max_pending batches, new ones are dropped and counted.
    |
    | mode: instead replaces Nightwatch's own ingest; alongside keeps it
    | and sends a copy through the queue. NIGHTOWL_ENABLED must be false,
    | or NightOwl's own ingest would write every record twice.
    |
    | Sampling has two layers: Nightwatch's own sampling decides what is
    | recorded at all, then these rates (0.0 to 1.0) decide what of that
    | is queued, per kind of execution. A batch with an exception is also
    | kept at the exceptions rate. max_batch_records caps one execution's
    | batch; past it, records are dropped and counted, but the
    | execution's own record and its exceptions are always kept.
    |
    | cache_store (null: the default store) holds the counters and the
    | per-batch claims that stop a redelivered batch from being written
    | twice. It must be shared by every worker (not array). claim_ttl is
    | how long, in seconds, a batch's claim is remembered.
    |
    | maintenance schedules the database upkeep the writer needs: every
    | minute, and the daily prune at prune_at (HH:MM).
    |
    */

    'telemetry' => [
        'enabled' => filter_var(env('OPS_TELEMETRY_ENABLED', false), FILTER_VALIDATE_BOOL),
        'mode' => env('OPS_TELEMETRY_MODE') ?: 'instead',
        'connection' => env('OPS_TELEMETRY_CONNECTION') ?: null,
        'queue' => env('OPS_TELEMETRY_QUEUE') ?: 'ops-telemetry',
        'max_pending' => 10000,
        'max_batch_records' => 10000,
        'sampling' => [
            'requests' => 1.0,
            'commands' => 1.0,
            'jobs' => 1.0,
            'scheduled_tasks' => 1.0,
            'exceptions' => 1.0,
        ],
        'cache_store' => env('OPS_TELEMETRY_CACHE_STORE') ?: null,
        'claim_ttl' => 86400,
        'maintenance' => [
            'enabled' => true,
            'prune_at' => '03:30',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Secrets
    |--------------------------------------------------------------------------
    |
    | Setting names the console masks: a name with a word part (split on _)
    | containing one of these patterns, case-insensitively, unless its last
    | part is ID. A value that is a URL with credentials
    | (scheme://user:pass@host) is masked whatever its name.
    |
    */

    'secrets' => [
        'sensitive_patterns' => [
            'SECRET', 'PASSWORD', 'PASS', 'PWD', 'TOKEN', 'KEY', 'PRIVATE', 'CREDENTIAL',
            'AUTH', 'SALT', 'SIGNATURE', 'DSN', 'WEBHOOK',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AWS
    |--------------------------------------------------------------------------
    |
    | Read-only AWS views per app, keyed by app id (lower-case letters,
    | digits, "-" and "_", at most 40 characters). Credentials come from
    | the AWS SDK's default chain (the task role on ECS); role_arn names a
    | role to assume for that app's reads instead (empty: none). Services:
    | ECS services shown for the app; log_group and stream_prefix are its
    | awslogs group and stream prefix (empty: no logs). self_service: the
    | key of the service the console itself runs on; actions refuse it
    | (empty: none). node_health.log_group: Container Insights'
    | performance log group (empty:
    | /aws/ecs/containerinsights/<cluster>/performance);
    | node_health.load_balancer: the ALB's ARN suffix (app/<name>/<id>),
    | for traffic per service (empty: no traffic). Queues: Redis
    | queues read on the host's Redis connection redis_connection.
    | Redis groups: ElastiCache replication groups, read on
    | redis_connection. cost_filters.tags: cost allocation tag => values
    | (empty: the whole account, so an app without tags also shows every
    | other app's spend in that account). An app looks like this:
    |
    |   'shop' => [
    |       'role_arn' => env('OPS_AWS_SHOP_ROLE_ARN'),
    |       'cluster' => 'shop',
    |       'services' => [
    |           'web' => ['label' => 'Web', 'service' => 'shop-web', 'container' => 'web',
    |                     'log_group' => '/ecs/shop', 'stream_prefix' => 'web/'],
    |       ],
    |       'node_health' => ['load_balancer' => 'app/shop/0123456789abcdef'],
    |       'queues' => [
    |           'web' => ['label' => 'Web', 'redis_connection' => 'default',
    |                     'redis_prefix' => 'shop_database_', 'queues' => ['default']],
    |       ],
    |       'redis_groups' => [
    |           'cache' => ['label' => 'Valkey', 'replication_group' => 'shop-redis',
    |                       'redis_connection' => 'default', 'memory_warning_percent' => 75],
    |       ],
    |       'aurora_cluster' => 'shop-aurora',
    |       'alarm_prefixes' => ['shop-ops-'],
    |       'cost_filters' => ['tags' => ['Project' => ['shop']]],
    |       'secrets' => [
    |           'settings' => ['label' => 'App settings', 'secret' => 'shop/settings',
    |                          'restart_service' => 'web', 'note' => null],
    |       ],
    |   ],
    |
    | secrets: the app's settings secrets, keyed by name; secret is the
    | secret's id, restart_service the key of the service to restart after
    | a change (empty: none) and note a hint shown with it (empty: none).
    | Only the hosting app's secrets are ever read or written.
    |
    | hosting_app: the id of the app this console runs in (empty: none,
    | and there is no default). It is the only target of AWS writes (Nodes
    | actions, Secrets), which run with the console task's own credentials
    | (the SDK's default chain), never with any app's role_arn. It is never
    | derived from console.app or from the first app.
    |
    */

    'aws' => [
        'region' => env('OPS_AWS_REGION') ?: 'us-east-1',
        'hosting_app' => env('OPS_AWS_HOSTING_APP') ?: null,
        'apps' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Costs
    |--------------------------------------------------------------------------
    |
    | Cost Explorer bills every request (USD 0.01) and refreshes a few times
    | a day: a successful read is cached for cache_hours, a failed one for
    | refresh_minutes, per app and filter. The read role needs
    | ce:GetCostAndUsage and ce:GetCostForecast.
    |
    */

    'costs' => [
        'cache_hours' => 6,
        'refresh_minutes' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Infra mode
    |--------------------------------------------------------------------------
    |
    | The Infra mode page reads the mode definitions (modes_path) and the
    | current mode (mode_path) from a GitHub repository on ref, and switches
    | by starting its workflow (workflow_dispatch, input "mode"). Without a
    | repo or workflow the page says it is not configured; api_url must be
    | https. The token is not configuration: it is the SettingsStore key
    | infra_mode.github_token (encrypted at rest), a fine-grained token with
    | Actions read/write and Contents read on that repository only.
    |
    */

    'infra_mode' => [
        'github' => [
            'api_url' => env('OPS_GITHUB_API_URL') ?: 'https://api.github.com',
            'repo' => env('OPS_GITHUB_REPO') ?: null,
            'ref' => env('OPS_GITHUB_REF') ?: 'main',
            'workflow' => env('OPS_GITHUB_INFRA_WORKFLOW') ?: null,
            'modes_path' => 'aws/terraform/infra-modes.json',
            'mode_path' => 'aws/terraform/mode.auto.tfvars',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | APM
    |--------------------------------------------------------------------------
    |
    | The Application pages read NightOwl's tables through connection, a
    | database connection the host defines with a SELECT-only login (null:
    | APM is not configured and the pages say so). write_connection is used
    | only to resolve, ignore or reopen an issue (null: no status buttons).
    | environments lists the NightOwl environment names the pickers offer;
    | empty offers the app's own environment (app.env). They are also what
    | this app's agent offers: a console reads a paired app's APM through
    | that app's agent (scope apm) and never connects to its database.
    | A status change on a paired app needs the scope act:apm granted on
    | both sides: in the console's registry and in that agent's scopes.
    |
    | Every text the agent returns is masked by the log redaction rules plus
    | redact.headers and redact.fields; Nightwatch's redact_headers and
    | redact_payload_fields and NightOwl's capture.redact_response_fields are
    | added when set. limits.text is the characters per text field
    | (200-20,000), limits.stack_trace those of a stack trace
    | (1,024-262,144) and limits.response_bytes one answer, JSON-encoded
    | (64 KiB-8 MiB): above it a read is refused and a timeline is cut.
    | APM reads of a paired app use fleet.timeout; raise it for long ranges.
    |
    */

    'apm' => [
        'connection' => env('OPS_APM_CONNECTION') ?: null,
        'write_connection' => env('OPS_APM_WRITE_CONNECTION') ?: null,
        'environments' => [],
        'redact' => ['headers' => [], 'fields' => []],
        'limits' => ['text' => 2000, 'stack_trace' => 32768, 'response_bytes' => 1048576],
    ],

    /*
    |--------------------------------------------------------------------------
    | Settings page
    |--------------------------------------------------------------------------
    |
    | The console's Settings page stores infra mode, telemetry, APM and agent
    | limit values in the SettingsStore; a stored value wins over this file
    | and its env. Every process re-reads them within 10 s through a version
    | stamp in cache_store (empty: the default store), which every instance
    | must share.
    |
    */

    'settings' => [
        'cache_store' => env('OPS_SETTINGS_CACHE_STORE') ?: null,
    ],

];
