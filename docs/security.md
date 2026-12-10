# Security and threat model

How the package protects the apps it watches, what it assumes, and what it does not cover.
To report a vulnerability, follow [SECURITY.md](../SECURITY.md).

Back to the [documentation index](README.md).

## Model

### Everything off by default

The agent role, the console role, telemetry and AWS writes are all off until you switch them
on. With the agent off, its routes do not exist. With `ops.agent.scopes` empty, a running agent
refuses every read and act route, health included. Pairing (`POST v1/pair`, which still
takes a valid one-time code) and a paired key's own `v1/pairing/rotate`, `retire` and `unpair`
stay open, because they check no scope. To shut every console out, turn the agent off.

### Keys

- Each app has one **Ed25519** key pair (`php artisan ops:keys`), kept in the settings store,
  encrypted with `APP_KEY` by the default store. Commands and pages show only the public key and
  its fingerprint (the SHA-256 key id).
- An agent trusts **at most two** console keys: those pinned in `ops.agent.consoles` and those
  paired with `ops:pair`, counted together. Two allow a rotation. With more than two, the agent
  refuses every request until at most two remain.
- The console pins each app's public key when it pairs, and trusts only answers signed by it.

### Signed requests

Every agent request is signed as an **RFC 9421** HTTP message signature with Ed25519 (label
`ops`, tag `laravel-awsops-request`). The signature covers:

- `@method`, `@authority`, `@path`, `@query` and `content-digest` (SHA-256 of the body), always;
- `ops-operator`, the operator's name, on every POST and whenever the header is sent;
- `ops-step-up`, the operator's last step-up (method and time), whenever it is sent.

The parameters carry `created`, a `nonce` (16 to 128 characters) and the `keyid`, which must be
the fingerprint of a trusted console key. The agent refuses a request when:

- a mandated component is missing, or an extra one is covered;
- `created` is in the future or **more than 60 seconds** old;
- the body does not match its digest;
- the nonce was seen before: nonces are kept **5 minutes** in `ops.agent.cache_store`, per key;
- the `Host` header does not match `OPS_AGENT_HOST`, when it is set;
- a step-up claim is newer than `created` or more than 300 seconds older.

Every refusal is the same `401`; the reason goes to the info log as one fixed word. When the
nonce store or the paired-key list cannot be read, the answer is `503`.

The authority is read from the raw `Host` header, never from `X-Forwarded-Host`, so a trusted
proxy cannot let the caller choose it.

### Signed responses

Every answer to a verified call is signed with the app's key. The signature covers `@status`,
the body's `content-digest` and the request's own signature, so an answer cannot be replayed
to another request. The console trusts an answer only when the pinned key signed it within the
last 60 seconds over the exact body; anything else is an error. Redirects are never followed.
An answer to a caller who proved nothing goes out unsigned.

### Scopes

Each console key holds a set of scopes (`read`, `apm`, `act:queues`, `act:cache`,
`act:artisan`, `act:apm`), and the agent's own `ops.agent.scopes` caps them: a key may use only
the scopes it was granted that are also in the cap. Every route names its scope. A missing scope
is a `403`, and a refused write scope is audited on the app. The three key-management routes
(`pairing/rotate`, `retire`, `unpair`) let a paired key manage only itself.

### Network limits

- **Host binding:** with `OPS_AGENT_HOST`, the agent routes exist only on that host, and the
  signed authority must match it.
- **IP allow-list:** `ops.agent.allowed_ips` answers `404` to everyone else, as with the role
  off.
- **Rate limit:** `ops.agent.rate_limit` requests per minute per client IP (default 300).

### Operators

- Every console request needs a second-factor check (TOTP or passkey) in the session, valid
  for `ops.console.mfa.session_minutes`.
- Every write needs a **step-up**: a TOTP code or passkey from the last five minutes, by the
  same operator, in the same session. The console sends the step-up time with the signed
  request, and the agent refuses an act without it.
- Each console permission is a Gate ability, checked through the `Operators` contract.
- Every write is **audited** on both sides: in the console's audit table and in the app's.
  Refused writes are audited too.

### No secrets in answers

No endpoint returns environment values, tokens or keys.

- No reader returns environment or config values.
- Before an answer is signed, it is swept for every value this app holds under a sensitive
  config or env name (`ops.secrets.sensitive_patterns`), credential URLs and the app key,
  wherever they appear. Values shorter than 6 characters are not swept. The sweep fails closed:
  if it cannot run, the answer is replaced by a plain server error.
- A server error's body is replaced before it leaves the app.
- APM text is masked by the log redaction rules and `ops.apm.redact`, and clipped to
  `ops.apm.limits`.
- The console never reads `ecs:DescribeTaskDefinition`, which returns env values; the
  Terraform read role does not grant it.

### AWS writes

AWS writes (Nodes actions, Secrets) go only to `ops.aws.hosting_app`, with the console task's
own credentials, never with an app's `role_arn`. Other apps are read-only from the console.

## Threat model

### Assets

- The console's private key: it can call every paired app within its scopes.
- Each app's private key: it signs that app's answers.
- AWS write credentials: the console task role of the hosting app.
- Secrets: the hosting app's Secrets Manager values, the settings store, and every app's env.
- Telemetry and APM data: request paths, queries, job names and exception traces.

### Actors

- A **network attacker** who can see or change traffic between the console and an app.
- A **stolen operator session**: someone who has an operator's session cookie.
- A **compromised member app**: someone who controls one watched app.
- A **compromised console**: someone who controls the console app or its key.

### Trust boundaries

- Between the console and each app: only signed requests and signed answers cross it.
- Between the operator's browser and the console: a session, a second factor, and a step-up
  for writes.
- Between the console and AWS: the console task role, or a per-app read role.
- Between the request and the telemetry queue: the queue holds raw records until a worker
  writes them.

### Threats and mitigations

| Threat | Mitigation | Residual risk |
| --- | --- | --- |
| A network attacker changes a request | Signature over method, authority, path, query and body digest | None known while the key is safe |
| A network attacker replays a request | `created` within 60 seconds, nonce kept 5 minutes | A replay to another member: see [Known limitations](#known-limitations) |
| A network attacker forges an answer | Signed responses bound to the request, pinned key | None known |
| A man in the middle during pairing | One-time code over TLS; fingerprints compared on both sides | Trust on first use if nobody compares the fingerprints |
| A stolen operator session reads | Second factor per session | Reads are open for the session's MFA window |
| A stolen operator session writes | Step-up from the last five minutes, audit on both sides | The TOTP step-up form is not throttled: see [Known limitations](#known-limitations) |
| A compromised member app attacks others | Its key only signs its own answers; it holds no console key | It can lie in its own answers |
| A compromised member app reads secrets of others | Reads go through each app's own agent; no shared credentials | None known |
| A compromised console | Each agent caps scopes; writes need the act scopes; audit on each app | It can call every paired app within its scopes and assert any step-up |
| A leaked secret in an answer | The answer sweep, redaction, no env readers | Values shorter than 6 characters, or held under a name that does not look sensitive |
| Telemetry data in the queue | A private queue, see [telemetry](telemetry.md#security) | Anyone with queue access reads the records |

## Known limitations

These are true of the current code. Plan around them.

- **Without `OPS_AGENT_HOST`, the caller chooses `Host`.** The signature covers the authority
  as the raw `Host` header. Two members that trust the same console key and accept any host
  would each accept a request captured from the other, within its 60 seconds, unless your
  infrastructure routes by host (separate domains, load-balancer host rules). Set
  `OPS_AGENT_HOST` on every member.
- **A reverse proxy must pass the original Host header.** The agent reads the raw `Host`. A
  proxy that rewrites it makes every request fail with `401` (reason `authority` in the log).
- **No clock skew is allowed for a future `created`.** A console clock ahead of the app's by
  even one second gets `401` (reason `time`). Keep both on NTP.
- **The TOTP step-up form is not throttled.** The MFA challenge (TOTP and passkey) and the
  passkey step-up allow 5 failed attempts per operator, then wait 60 seconds. A wrong code in
  the TOTP step-up form on a page is audited (`step_up.failed`) but not rate-limited.
- **A console key rotation interrupted at the switch can stall the next one.** If the process
  stops after the new key was stored but before the pending copy was cleared, rotating again
  still finishes the old rotation (every app drops the old key). The leftover pending copy is
  then equal to the current key, so the next rotation offers the current key again, every app
  refuses it as the same key, and the rotation does not proceed. Remove the settings key
  `signing.ed25519_pending_secret_key` before rotating again.
- **A paired console is granted every scope.** Only the agent's `ops.agent.scopes` limits what
  it may do there. Keep that list as short as the app needs.
- **Apps skipped during a console key rotation keep trusting the old public key.** Untrusted
  apps (status other than trusted) are skipped and named. Their trust entry stays, although
  the old secret no longer exists. Unpair it there with `php artisan ops:unpair <key id>`.
- **The answer sweep matches values of 6 characters or more** under sensitive-looking names.
  A short secret, or one under an ordinary name, is not masked.
