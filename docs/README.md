# Documentation

The documentation is split by audience. Start with the part that matches what
you want to do.

## Survey Authors

People who build surveys with recording questions and download the
recordings.

- [Guide For Survey Authors](user/survey-authors.md): adding recording
  questions in the new and the classic editor, quality presets, the technical
  check, the Recordings page, file names and retention.
- [Anleitung für Studienautor:innen](user/survey-authors.de.md): the complete
  guide in German.

## Server Administrators

People who install, configure, update and run the plugin and the upload
service.

- [Installation With Docker](admin/installation-docker.md): the reference
  setup with Docker Compose behind Traefik.
- [Installation Without Docker](admin/installation-manual.md): Apache or
  nginx with PHP and ffmpeg, systemd timers or cron.
- [Configuration Reference](admin/configuration.md): every setting, where it
  is set and its default, plus the recording limits.
- [Operations](admin/operations.md): recording questions, media
  check, disk protection, orphan cleanup, researcher access, secret rotation,
  retention.
- [Updating](admin/upgrade.md): what to do on every update, one-time
  migration steps from earlier versions, and rollback.
- [Troubleshooting](admin/troubleshooting.md): error codes and what they mean.
- [Security Model](admin/security-model.md): roles, the signing secret,
  upload and admin grants, admin API isolation, logs, data inventory,
  encryption at rest and an incident runbook.
- [Privacy](admin/privacy.md): data inventory, logs, access model, deletion,
  backups, participant requests.
- [Compatibility](admin/compatibility.md): tested LimeSurvey, PHP and browser
  versions.

## Developers

People who change the code.

- [Architecture](developer/architecture.md): components, data flow, upload
  protocol, storage, security invariants and where to change what.
- [Testing](developer/testing.md): quick checks, integration tests, demo
  stacks and release packaging.
- [Local Stacks](../dev/README.md): demo and development stacks on a local
  machine.
- [Design Decisions](developer/decisions/README.md): why the system is built
  the way it is (separate upload service, storage and data lifecycle,
  quality presets, Recordings page, new editor).
- [Contributing](../CONTRIBUTING.md): development setup, code style and the
  pull request flow.
- [`../AGENTS.md`](../AGENTS.md): short orientation for AI coding agents
  (conventions, commands, pitfalls).

## Maintainers

- [Maintaining](../MAINTAINING.md): releases, pinned dependencies,
  translations and checks after a LimeSurvey update.
- [Security Policy](../SECURITY.md): how to report a vulnerability, supported
  versions and scope.
- [Changelog](../CHANGELOG.md): changes per release.
