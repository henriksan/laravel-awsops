# Documentation

Read the pages in this order. The [README](../README.md) has the short version.

1. [Installing the agent](install-agent.md): the role that runs in every app.
2. [Installing the console](install-console.md): the ops panel that watches many apps.
3. [Pairing and key rotation](pairing.md): connecting a console to an app, and replacing keys.
4. [Configuration reference](configuration.md): every `ops.*` key and `OPS_*` variable.
5. [Security and threat model](security.md): how requests are signed, what is protected, and the known limitations.
6. [Telemetry through the queue](telemetry.md): Nightwatch records written to NightOwl by your queue workers.
7. [The AWS kit](aws.md): the scaffold, the Terraform module, the workflows and infra modes.
8. [Upgrading](upgrading.md): from the platform module this package was extracted from, and between 0.x versions.
9. [FAQ](faq.md): short answers to common questions.

Project files:

- [CHANGELOG.md](../CHANGELOG.md): what changed in each release.
- [CONTRIBUTING.md](../CONTRIBUTING.md): development setup, the gates and the versioning policy.
- [SECURITY.md](../SECURITY.md): supported versions and how to report a vulnerability.
