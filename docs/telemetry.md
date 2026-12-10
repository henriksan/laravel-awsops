# Telemetry through the queue

This guide covers setup, workers, delivery guarantees and the status check for the package's
telemetry feature.

Back to the [documentation index](README.md).

## What it does

[Laravel Nightwatch](https://nightwatch.laravel.com) records every request, job, command and
scheduled task in your app. [NightOwl](https://github.com/henriksan/nightowl-agent) stores those
records in your own PostgreSQL database. Normally that needs a long-running NightOwl agent
process that receives records over TCP.

With telemetry on, this package replaces that agent process. Each execution's records are
pushed as one batch onto a low-priority queue, and a queued job (`WriteTelemetryBatch`) writes
the batch with NightOwl's own `RecordWriter`. Your existing queue workers do the writing, so
there is no new process to run.

Telemetry never fails or slows the host request. Every step on the request side is fail-open:
if the queue is down or full, the batch is dropped and counted, and the response is unchanged.

Telemetry depends only on `ops.telemetry.enabled`. It works with the agent role, the console
role, both or neither.

## Install

1. NightOwl's agent is installed from a VCS repository. A package's `repositories` key is not
   inherited, so add it to your app's `composer.json`. With `no-api`, Composer clones it with
   plain git, so no GitHub token is needed:

   ```json
   "repositories": [
       { "type": "vcs", "url": "https://github.com/henriksan/nightowl-agent", "no-api": true }
   ]
   ```

2. Require both packages. They are optional for this package (listed under `suggest`), so
   apps that do not use telemetry pull in nothing new:

   ```bash
   composer require laravel/nightwatch:^1.26 nightowl/agent:2.4.8
   ```

3. Point NightOwl at its PostgreSQL database with the `NIGHTOWL_DB_*` variables (see NightOwl's
   own configuration), then create its tables:

   ```bash
   php artisan nightowl:migrate
   ```

4. Switch telemetry on and NightOwl's own ingest off in `.env`:

   ```dotenv
   OPS_TELEMETRY_ENABLED=true
   NIGHTOWL_ENABLED=false
   ```

   `NIGHTOWL_ENABLED=false` is required. With NightOwl's own ingest on as well, every record
   would be written twice, so telemetry refuses to start and says why.

5. Make sure a worker takes the `ops-telemetry` queue (see
   [Running it without a new process](#running-it-without-a-new-process)) and that the
   scheduler runs (see [Scheduler](#scheduler)).

6. Check it:

   ```bash
   php artisan ops:telemetry:status
   ```

If telemetry is on but a package is missing, your app keeps working. Telemetry stays off, one
line naming the missing package is written to the PHP error log, and `ops:telemetry:status`
prints the same message and exits with 1.

## Modes

Set the mode with `OPS_TELEMETRY_MODE` (`ops.telemetry.mode`):

- **`instead`** (default): the queue replaces Nightwatch's own ingest. You need neither the
  Nightwatch agent process nor the NightOwl agent process. Records Nightwatch buffered before
  the switch are moved over.
- **`alongside`**: Nightwatch keeps its own ingest, for example to keep sending to Nightwatch
  cloud, and a copy of every record also goes through the queue to NightOwl. Records are
  copied, not moved.

Telemetry also stays off, with the reason shown by `ops:telemetry:status`, when Nightwatch is
not active or is disabled (`NIGHTWATCH_ENABLED`), or when the queue connection is refused (see
below).

## Configuration reference

Publish the config with `php artisan vendor:publish --tag=ops-config`. Every key lives under
`ops.telemetry`:

| Key | Default | Meaning |
| --- | --- | --- |
| `enabled` | `false` (`OPS_TELEMETRY_ENABLED`) | Turns telemetry on. Off by default: nothing is wired and nothing is scheduled. |
| `mode` | `instead` (`OPS_TELEMETRY_MODE`) | `instead` or `alongside`, see [Modes](#modes). Any other value keeps telemetry off and `ops:telemetry:status` names it. |
| `connection` | `null` (`OPS_TELEMETRY_CONNECTION`) | The queue connection. `null` uses the app's default (`queue.default`), which is Redis in most apps. |
| `queue` | `ops-telemetry` (`OPS_TELEMETRY_QUEUE`) | The queue name batches are pushed onto. |
| `max_pending` | `10000` | Backpressure: when the queue already holds this many batches, new ones are dropped and counted. |
| `max_batch_records` | `10000` | The most records one execution's batch keeps (100 to 1 000 000), see [Batching](#batching). |
| `sampling.requests` | `1.0` | Share of request batches queued, from 0.0 to 1.0, see [Sampling](#sampling). |
| `sampling.commands` | `1.0` | Share of command batches queued. |
| `sampling.jobs` | `1.0` | Share of queued-job batches queued. |
| `sampling.scheduled_tasks` | `1.0` | Share of scheduled-task batches queued. |
| `sampling.exceptions` | `1.0` | Second chance for a batch the rates above dropped, when it holds an exception. |
| `cache_store` | `null` (`OPS_TELEMETRY_CACHE_STORE`) | The cache store for counters and batch claims. `null` uses the default store. It must be shared by every worker (not `array`). |
| `claim_ttl` | `86400` | How long, in seconds, a batch's claim is remembered (60 to 604 800). |
| `maintenance.enabled` | `true` | Schedules NightOwl's upkeep, see [Scheduler](#scheduler). |
| `maintenance.prune_at` | `'03:30'` | Time of day (`HH:MM`, in the scheduler's timezone) for the daily `nightowl:prune`. |

### Queue connections

The connection must be a real queue. Connections using the `sync`, `deferred`, `background` or
`null` driver are refused: they would write telemetry inside the host process or drop it
silently. Redis, database and SQS connections work.

**SQS:** an SQS message is limited to 256 KB. Batches are gzip-compressed and base64-encoded,
so most fit easily, but a single execution with thousands of large records can exceed the
limit; that push fails, is counted as an ingest error and the request carries on. Lower
`max_batch_records` or use Redis if this happens.

**The claim store** (`cache_store`) must be shared by every worker and must not evict keys
before `claim_ttl`: use Redis without an LRU eviction policy (`maxmemory-policy noeviction`, or
a separate instance), the database store, or DynamoDB. An `array` store or an evicting cache
reopens the window described under [Delivery guarantees](#delivery-guarantees).

**A queue that is down** costs the first request its connect timeout. The push then fails, is
counted as an ingest error, and for the next 5 seconds that process skips the queue
straight away (each skipped batch is counted as an ingest error too) before it tries again.

### Redis timeouts

A Redis queue that hangs (it accepts the connection but does not answer) is worse than one
that is down: each push waits for the connection's timeouts, not for a refused connect. One
push runs two commands, the queue size check and the push itself, so an execution can wait
up to the connect `timeout` plus twice the `read_timeout` before the push fails. After that
failure the process skips the queue for 5 seconds, then the next push pays the same wait
again. The counters live in `cache_store`; when that is the same hanging Redis, each counter
update waits too.

Give the telemetry queue a Redis connection of its own in `config/database.php` with short
timeouts, and point the queue connection in `config/queue.php` at it:

```php
'redis' => [
    // ...
    'telemetry' => [
        'url' => env('REDIS_URL'),
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'password' => env('REDIS_PASSWORD'),
        'port' => env('REDIS_PORT', '6379'),
        'database' => env('REDIS_DB', '0'),
        'timeout' => 1,
        'read_timeout' => 1,
    ],
],
```

Laravel's default Redis connections set no `read_timeout`, so PHP's own socket default
(`default_socket_timeout`, 60 seconds) applies to a hanging Redis.

## Running it without a new process

Let your existing workers take the telemetry queue, listed **last** so it never delays your
own jobs:

```bash
php artisan queue:work redis --queue=default,ops-telemetry
```

With Horizon, add a supervisor for `ops-telemetry` with the lowest priority and a single
process, listed after your own supervisors:

```php
'environments' => [
    'production' => [
        // your supervisors first ...
        'ops-telemetry' => [
            'connection' => 'redis',
            'queue' => ['ops-telemetry'],
            'balance' => false,
            'maxProcesses' => 1,
            'nice' => 10,
        ],
    ],
],
```

The telemetry job times out after 120 seconds and is tried 3 times (back-off 10 s, then 60 s).
The connection's `retry_after` (in `config/queue.php`) must be greater than 120, or a slow
write could be handed to a second worker while the first is still writing.

## Scheduler

When telemetry is enabled and both packages are installed, the package schedules the upkeep
the NightOwl agent process used to run itself:

- `ops:telemetry:maintain` every minute: partition leftovers, the concurrency rollup, worker
  saturation, and partition upkeep at most once an hour.
- `nightowl:prune` once a day at `prune_at` (`03:30` by default): NightOwl's retention.

Both run `onOneServer()` and `withoutOverlapping()`, so your default cache must support atomic
locks (Redis, database, Memcached or DynamoDB). Per-batch rollups are written by the job
itself and need no schedule.

To run the upkeep yourself instead, set `ops.telemetry.maintenance.enabled` to `false`.
`php artisan ops:telemetry:maintain --partitions` runs partition upkeep straight away.

## Batching

- Each request, job, command or scheduled task produces exactly **one** batch, pushed when the
  execution ends. Nothing is written during the execution.
- Nightwatch's own "buffer full" signal is ignored, and urgent records (an unhandled exception)
  join the same batch. If the process dies before the execution ends (a fatal error), the
  records still buffered are pushed once at shutdown.
- `max_batch_records` caps memory: a batch is never split. Past the cap, further records are
  dropped and counted as `dropped_records`, except the execution's own record (`request`,
  `command`, `job-attempt`, `scheduled-task`) and its `exception` records, which are always
  kept.
- **Explicit `Nightwatch::digest()` calls.** If your own code calls `Nightwatch::digest()` in
  the middle of an execution, it asks for an extra batch on purpose, and that batch is pushed.
  The package itself never splits an execution.
- **Long-running commands** (a daemon, `queue:work` itself, a command that loops for hours)
  hold their records in memory until they finish. Keep `max_batch_records` low enough for
  your memory budget, or exclude such commands with Nightwatch's own sampling.

## Sampling

Sampling has two layers:

1. **Nightwatch's own rates** (`nightwatch.sampling.*`) decide what is recorded at all. An
   execution Nightwatch does not sample is discarded and never queued.
2. **`ops.telemetry.sampling.*`** then decides what of that is queued, by the kind of the
   batch's root record: `requests`, `jobs`, `scheduled_tasks` or `commands`. A batch with no
   root record is always kept.

A batch the kind rate drops is still kept if it holds an `exception` record and wins a roll at
the `exceptions` rate. With `alongside` you can send everything to Nightwatch cloud and only a
fraction to NightOwl.

## Delivery guarantees

Delivery is **at most once, except in the windows below**: a batch is written once or, in the
rare cases listed below, lost and counted. Two things can re-run a write, and each has its own
guard. One narrow window, [a rejected COMMIT whose outcome is unknown](#a-rejected-commit-whose-outcome-is-unknown),
can still write a batch twice.

### The commit fence

NightOwl's writer retries a whole batch by itself when it sees a connection error. That is
safe before `COMMIT`, because nothing has been stored yet. It is not safe when the connection
drops just after PostgreSQL has committed but before the worker hears back: a plain retry would
store every row a second time.

The package's writer watches for that moment. Once `COMMIT` has been sent, any attempt by
NightOwl's writer to reconnect and start over is stopped before a single row is re-sent. The
batch is then marked `ambiguous`: it was stored once (if the `COMMIT` landed) or not at all
(if it did not), and it is never retried. A connection error **before** `COMMIT` still gets
NightOwl's own retry.

### Claims

Each batch carries an id, and the job claims that id in `cache_store` **before** it writes:

- The claim is taken atomically (`writing`) before NightOwl's writer opens its transaction, so
  two workers handed the same batch never both write it. It is set to `written` after success.
- A redelivered batch whose claim says `written` is skipped and counted as
  `duplicates_skipped`. A worker that dies right after `COMMIT` therefore never writes the
  batch twice.
- The claim is released for a queue retry only when the writer can show nothing committed:
  `COMMIT` was never sent, or PostgreSQL itself rejected the transaction. Then the retry writes
  the batch exactly once (the job is tried up to 3 times).
- If the claim store is down, the job fails and the queue retries it later; it never writes
  without a claim.

### The `ambiguous` counter

A batch is counted as `ambiguous` when the job cannot tell whether it was written: the commit
fence stopped a retry after `COMMIT`, the connection was lost while `COMMIT` was in flight, an
unknown error occurred, or a redelivery found a claim still in the `writing` state (its
previous worker died). Ambiguous batches are never retried, so they may be lost, but they are
never written twice. Each is counted once.

### The windows that remain

- **A claim evicted from the store.** A claim lives for `claim_ttl` seconds. A batch
  redelivered after its claim expired or was evicted (an LRU cache under memory pressure, or an
  `array` store) is written again. Keep `claim_ttl` above your queue's longest retry delay and
  use a store that does not evict.
- **A worker that dies mid-write.** A worker killed after the claim and before `COMMIT`
  completes loses that one batch (the transaction rolls back, and the redelivery finds the
  claim in `writing`). It is counted as `ambiguous`.
- **A `COMMIT` whose outcome is unknown.** When the connection is lost while `COMMIT` is in
  flight, the batch is either stored once or lost; it is counted as `ambiguous`.

### A rejected COMMIT whose outcome is unknown

After `COMMIT` was sent, the writer decides from the error PostgreSQL reported
(`NightOwlWriter::verdict()`, rule 5): an error that is not a connection error, with a SQLSTATE
other than `HY000` and outside class `08`, counts as **rolled back**. The claim is released and
the queue retries the batch.

That is right for a COMMIT PostgreSQL itself refused (a deferred constraint, class `23`). It
is not certain for SQLSTATE class `57` (operator intervention, for example `57P01`
`admin_shutdown` when the server shuts down), class `58` (system error) or class `XX`
(internal error): the transaction may have committed before the error. NightOwl's writer does
not treat these classes as connection errors either, so it does not reconnect and the commit
fence never sees a retry. If such a COMMIT did land, the queue retry writes the batch a
second time. These errors are rare (a server shutdown, a crash or an I/O failure during
`COMMIT`).

### Sizing the claim store

The store holds about one small key per batch for `claim_ttl` seconds, plus a handful of
counter keys. At 100 executions per second and the default 86 400 seconds, that is about
8 640 000 keys.

## No feedback loop

The telemetry job is never recorded as telemetry:

- The push onto the queue happens while Nightwatch's recording is paused, so neither the
  queued-job record nor the queue's own writes are recorded, and the pushed job is marked as
  not sampled.
- `WriteTelemetryBatch` switches Nightwatch's sampling off for its own execution.
- Any batch that still contains the telemetry job's own execution is dropped and counted as
  `self_excluded`.

## Checking it

```bash
php artisan ops:telemetry:status
```

It prints:

- **Telemetry:** `on` or `off`, and why (for example the missing package, `NIGHTOWL_ENABLED`
  still on, or a refused queue driver).
- **Mode:** `instead` or `alongside`.
- **Queue:** the connection, queue name and driver.
- **Pending batches:** the queue's size against `max_pending`.
- **Written:** batches and records written, and the time of the last write.
- **Dropped:** batches dropped by backpressure, records over the record cap
  (`dropped_records`), batches sampled out, and the telemetry job's own executions
  (`self_excluded`).
- **Errors:** ingest errors on the request side, failed batches, `ambiguous` batches and
  `duplicates_skipped`.
- **Last error:** the exception class, the SQLSTATE when there is one, and when it happened.
- **Claims store:** the store name and driver, with a warning when it is `array`.

A pending count shown as `unavailable` could not be read (no connection, or the queue is
unreachable; the exception class is shown).

A counter shown as `?` could not be read (the cache store is unreachable).

Exit codes: **0** when telemetry is on, **1** when it is off. Use it in a health check or a
deploy step.

`ops:telemetry:maintain` exits 1 when telemetry is off, a package is missing or a maintenance
step failed, and prints one line per step.

## Security

- The queue holds each batch until it is written: request paths, query text, job names and
  exception traces as Nightwatch records them. Use a private Redis (or other queue) reachable
  only from your app, with authentication and TLS where it crosses a network.
- `ops:telemetry:status` and `ops:telemetry:maintain` print only class names, SQLSTATEs,
  counts and times: never an exception message, a host, a user name, a password or a token.
- The last error is stored as its class, SQLSTATE and time only; error text is never stored.
- Batches hold the same records Nightwatch would send; they sit in your own queue and are
  written to your own database.

## Troubleshooting

- **`Telemetry: off`.** Read the reason on the same line. The usual ones: a missing package
  (run the `composer require` above), `NIGHTOWL_ENABLED` not set to `false`, Nightwatch
  disabled, or a `sync` queue connection.
- **Pending batches keep growing.** No worker takes `ops-telemetry`. Add it to a worker's
  `--queue` list or add the Horizon supervisor above.
- **`Dropped: backpressure` keeps rising.** The worker cannot keep up. Give the supervisor
  more time, raise `max_pending`, or lower the `ops.telemetry.sampling.*` rates.
- **`ambiguous` keeps rising.** Workers are being killed mid-write (check memory limits and
  deploy shutdowns) or the database connection drops. Check `retry_after` is above 120.
- **`Errors: ingest` keeps rising.** The request side cannot reach the queue (or SQS rejects an
  oversized batch). Check the connection named on the `Queue:` line.
- **The claims store warning.** Set `OPS_TELEMETRY_CACHE_STORE` to a shared store such as
  `redis`.
- **Partitions or rollups are missing.** The scheduler is not running, or
  `ops.telemetry.maintenance.enabled` is `false`. Run `php artisan schedule:list` to check.
