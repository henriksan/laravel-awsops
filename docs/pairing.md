# Pairing and key rotation

A console and an app trust each other through their Ed25519 keys. Pairing exchanges the keys
with a one-time code; rotation replaces them later.

Back to the [documentation index](README.md).

## Pairing an app

On the app (agent role on, see [installing the agent](install-agent.md)):

```bash
php artisan ops:pair
```

It creates the app's key pair if there is none yet, then prints:

- a **one-time code** of 10 characters (shown as `XXXXX-XXXXX`), **valid for 10 minutes** and
  only once;
- the app's fingerprint (key id).

The code is never stored in plain text: only its SHA-256 hash is kept in the settings store.
Its single use is claimed atomically in `ops.agent.cache_store`, as nonces are. Five wrong
tries burn the code, and issuing a new code replaces the old one.

On the console, open **Apps → Add app** (needs the `fleet` permission and a step-up) and
enter:

- a key (the app's id in the console) and a name;
- the environment;
- the app's base URL (`https`; plain `http` only in the `local` environment);
- the code;
- the scopes this console may use on the app;
- optionally the app's ECS cluster, services, log groups, queues and read role ARN.

The console signs the pairing request with its own key and sends its public key and the code.
The app accepts the code, stores the console's key as paired, and answers with its own public
key, signed by that key. The console pins that key. From then on, every request is checked
against the pinned keys on both sides.

**Compare the fingerprints.** The console shows the app's fingerprint; it must be the one
`ops:pair` printed. On the app, `php artisan ops:pair --list` shows the console's fingerprint;
it must be the one the console's Apps page shows. This is the defence against a man in the
middle who holds a valid TLS certificate.

### What a paired console may do

A paired console key is granted every scope on the app. What it may actually use is limited
twice:

- by the app's `ops.agent.scopes`, the agent's own cap;
- by the scopes the console chose for the app (Apps → Edit scopes), which the console never
  exceeds.

### Listing and unpairing

```bash
php artisan ops:pair --list
php artisan ops:unpair <key id>
php artisan ops:unpair <key id> --force
```

- `ops:pair --list` shows every trusted console key: those from `ops.agent.consoles` and the
  paired ones, with when they were paired and which key each replaces during a rotation. It
  issues no code.
- `ops:unpair <key id>` stops trusting a paired console key (64 hexadecimal characters, as the
  list shows it). It asks first; `--force` does not. Unpairing is audited. A key from
  `ops.agent.consoles` cannot be unpaired: remove it from the config instead.
- **Remove** on the console's Apps page unpairs the app on its side (best effort) and drops the
  row.

### The limit of two

Config keys and paired keys together are limited to **two** per app. Two allow a rotation.
While two are trusted, pairing is refused until you unpair one. With more than two (for
example, two in the config and one paired), the app refuses every request until at most two
remain.

## Rotating the console key

On the console's Apps page, **Rotate console key** (needs the `fleet` permission and a step-up)
replaces the console's key across every trusted app. It is a state machine that a failure
leaves in a safe state:

1. A pending key is introduced to every trusted app (`pairing/rotate`, signed with the current
   key), so each app trusts both keys.
2. Only when every app accepted, the console switches to the pending key. The old secret is
   discarded, and the old fingerprint is remembered.
3. Each app drops the old key (`pairing/retire`, signed with the new key). When all did, the
   marker is forgotten.

If an app refuses or cannot be reached, the rotation stops and says which app. Fix or remove
that app, then **rotate again: it resumes** where it stopped. Every attempt is audited as
`fleet.console_key_rotated`, with the phase (`start`, `resume` or `retire`).

Apps whose status is not trusted are skipped and named; they keep trusting the old public key.
See [Known limitations](security.md#known-limitations).

## Rotating an app's key

```bash
php artisan ops:keys --rotate
php artisan ops:keys --rotate --force
```

This replaces the app's key pair at once (it asks first; `--force` does not) and prints the
new public key and fingerprint. Every console that pinned the old fingerprint stops trusting
the app's answers. Remove the app on each console and add it again with a new `ops:pair` code.

On a console, `ops:keys --rotate` replaces the console's key at once and drops any rotation in
progress: every app stops trusting the console until it is paired again. Use **Rotate console
key** on the Apps page instead.

## Pinning a console key in the config

Instead of pairing, an app can pin a console key in `config/ops.php`:

```php
'consoles' => [
    ['public_key' => '<base64 from php artisan ops:keys on the console>', 'scopes' => ['read']],
],
```

The `scopes` listed there are what that key was granted; the agent's `ops.agent.scopes` still
caps them. A config key counts toward the limit of two.

The console cannot rotate a key an app pins in the config: that app refuses `pairing/rotate`
for it, so **Rotate console key** stops at step 1 and keeps the old key. To rotate a
config-pinned key:

1. Rotate the console's key with `php artisan ops:keys --rotate` on the console, and note the
   new public key it prints.
2. Add the new key as a second entry in each app's `ops.agent.consoles`, and deploy.
3. Remove the old entry, and deploy again.

Between steps 1 and 2 the apps refuse the console. To avoid that gap, pair the apps instead of
pinning the key.
