# Security policy

laravel-awsops runs with access to your AWS accounts and your apps' operations, so
security reports get priority over everything else.

## Supported versions

| Version | Supported |
| ------- | --------- |
| 0.1.x   | Yes       |
| < 0.1   | No        |

While the package is 0.x, security fixes go to the latest minor release only. Older
minors are not patched; upgrade to the latest minor to get a fix.

## Reporting a vulnerability

Report vulnerabilities through GitHub private vulnerability reporting:

https://github.com/henriksan/laravel-awsops/security/advisories/new

Never open a public issue, discussion or pull request for a security problem. Reports
are taken through GitHub only, so the report and the discussion stay private until a fix
is released.

### What to include

- the package version (`composer show henriksan/laravel-awsops`);
- the role involved: agent, console, or both;
- the relevant configuration, with every secret, token, key, hostname and account id
  removed;
- the steps to reproduce;
- the impact: what an attacker can read, change or run, and from where.

## Response

- An acknowledgement within 7 days of the report.
- For a confirmed issue, a fix or a mitigation plan within 30 days.

You will be kept informed while the fix is prepared, and credited in the advisory unless
you ask not to be.

## Scope

In scope:

- the package code;
- the agent API and its request signing;
- the Terraform module;
- the scaffolded stubs and workflows.

Out of scope:

- the host app's own code;
- third-party packages (please report those upstream);
- misconfiguration contrary to the documentation.

## Coordinated disclosure

A confirmed vulnerability is fixed in a new release and disclosed through a GitHub
Security Advisory, with an entry under `### Security` in `CHANGELOG.md`.

## Security-relevant defaults

- Every feature is off by default; nothing is exposed until you enable it.
- Every agent request is signed (RFC 9421, Ed25519), scoped and replay-protected.
- No endpoint returns env values, tokens or keys.
- Every write from the console needs step-up authentication and is audited on both the
  console and the agent.

How the package is secured: [docs/security.md](docs/security.md).
