# Telemetry fixtures

Six batches as the installed `laravel/nightwatch` (**v1.30.7**) sends them, one
JSON list of records per file. They were recorded from real executions under
Testbench through the package's own `QueueIngest`, then decoded from the queued
`WriteTelemetryBatch`:

| File | Execution |
|------|-----------|
| `request.json` | a GET to a route returning 200 |
| `query.json` | a request running two distinct queries (`select 1`, `select 2`) |
| `exception.json` | a request that `report()`s `RuntimeException('fixture')` |
| `cache.json` | a request with a cache miss, a write and a hit on the array store |
| `outgoing-request.json` | a request calling `Http::get('https://example.test/ping')` under `Http::fake()` |
| `job.json` | a real `queue:work --once` running `Tests\Support\TelemetryProbeJob` (its `job-attempt` and queries) |

Every sensor fired under Testbench, so no fixture was built from a lower-level
Nightwatch call.

## What they hold

Synthetic test data only: no hosts, tokens, passwords or users. Records are kept
exactly as decoded, except that:

- `nightwatch.server` and `nightwatch.deployment` are set to `fixture-server` and
  `fixture-deploy` while recording;
- the package's absolute path is replaced by `/app` and the machine's host name
  by `fixture-host`.

`FixtureDriftTest` checks on every run that each file is a list holding its root
type, that it still matches what the installed Nightwatch records (per record
type, the sorted key sets), and that it holds no `/home/` path, no password,
token or secret, no IPv4 address other than `127.0.0.1`, and only the fixture
server and deploy values.

## Re-recording

After a Nightwatch upgrade changes the payload shape, the drift case fails and
names the record type and keys. Re-record with
`OPS_TELEMETRY_RECORD_FIXTURES=1` set for the test process (see the note on
environment variables below), running only `FixtureDriftTest.php`. Otherwise
the recording case is skipped with that reason. The drift case may fail in the
recording run itself, because it can run before the files are rewritten. Run
once more without the variable to confirm. Update the Nightwatch version above
and review the diff before committing.

## PostgreSQL tests

`NightOwlWriterContractTest`, `RedeliveryPostgresTest` and
`CommitFencePostgresTest` write these fixtures through `NightOwlWriter` into a
real NightOwl schema (storage v2). They run only when `OPS_TEST_PGSQL_DATABASE`
is set. Otherwise they are skipped with the reason:

| Variable | Default |
|----------|---------|
| `OPS_TEST_PGSQL_HOST` | `127.0.0.1` |
| `OPS_TEST_PGSQL_PORT` | `5432` |
| `OPS_TEST_PGSQL_DATABASE` | (none: the tests are skipped) |
| `OPS_TEST_PGSQL_USERNAME` | `postgres` |
| `OPS_TEST_PGSQL_PASSWORD` | empty |

**Use a throwaway database only.** The tests run `nightowl:migrate --no-backfill`
once per process and truncate every `nightowl_*` table before each test. Never
point them at a real NightOwl database. Start a fresh container on a free port,
and never stop or reuse a PostgreSQL container that is already running:

```bash
PORT=$(python3 -c 'import socket; s=socket.socket(); s.bind(("", 0)); print(s.getsockname()[1])')
podman run -d --rm --name ops-telemetry-pg-$PORT -e POSTGRES_PASSWORD=throwaway \
  -e POSTGRES_DB=ops_telemetry -p $PORT:5432 docker.io/library/postgres:17-alpine
# ... run the tests ...
podman stop ops-telemetry-pg-$PORT
```

The forking cases (a worker SIGKILLed after COMMIT or mid-transaction, and the
whole of `CommitFencePostgresTest`, whose fault proxy is a forked child) also need
the `pcntl` and `posix` extensions. Without them they are skipped with that
reason. The proxy needs `sslmode=disable` between the writer and itself, which
the tests set, so it can see `COMMIT` and `BEGIN` on the wire.

### Environment variables and a containerised `php`

If `php` is a wrapper that runs PHP in a container (for example lerd), the shell's
environment variables do not reach the test process. Use a temporary copy of
`phpunit.xml.dist` instead, with the variables in its `<php>` block. Point
`OPS_TEST_PGSQL_HOST` at `host.containers.internal`, so it reaches the host's
published port. Delete the copy afterwards:

```xml
<env name="OPS_TEST_PGSQL_HOST" value="host.containers.internal"/>
<env name="OPS_TEST_PGSQL_PORT" value="54321"/>
<env name="OPS_TEST_PGSQL_DATABASE" value="ops_telemetry"/>
<env name="OPS_TEST_PGSQL_PASSWORD" value="throwaway"/>
```

```bash
php -d memory_limit=1G vendor/bin/pest -c phpunit.pg-tmp.xml tests/Feature/Telemetry
rm phpunit.pg-tmp.xml
```
