# Security Policy

## Reporting A Vulnerability

Report vulnerabilities privately through a **GitHub security advisory** of
this repository: open the repository's **Security** tab and choose **Report a
vulnerability**. Do not open a public issue, pull request or discussion for a
suspected vulnerability.

Include:

- the affected version and deployment type (Docker example, without Docker,
  other);
- the component and, if known, the endpoint or file;
- steps to reproduce with synthetic data;
- the impact you expect and any workaround you know.

Never include real signing secrets, passwords, recordings, participant data or
production URLs. Use `example.org` addresses and synthetic values.

The maintainers acknowledge the report in the advisory, reproduce it, prepare
a fix in a private fork of the advisory where needed, publish a release and
then the advisory. Reporters are credited in the advisory unless they ask not
to be.

## Supported Versions

| Version | Security fixes |
| --- | --- |
| 2.0.x | yes |
| older | no; update to the newest 2.0.x release ([Updating](docs/admin/upgrade.md)) |

## Scope

In scope:

- the LimeSurvey plugin `plugin/MediaRecordingQuestion/` (PHP and browser
  JavaScript);
- the upload service `upload-service/` (upload, deletion, health and admin
  routes, cleanup job, Docker image);
- the deployment examples in `deploy/` as shipped (Compose files, web server,
  php-fpm and systemd examples), for example a route that exposes the admin
  API or a permission that makes recordings world-readable.

Out of scope:

- vulnerabilities in LimeSurvey itself, PHP, ffmpeg, Apache, nginx, Traefik,
  Docker images or browsers: report them to their projects (a problem in how
  this project *uses* them is in scope);
- the local development and demo stacks in `dev/` and the test fixtures,
  which use synthetic, published credentials on localhost by design;
- installations that deviate from the documentation, for example without
  HTTPS, with a weak or shared signing secret, with
  `MEDIA_RECORDING_ADMIN_ALLOW_PROXIED=1` and no protection at the proxy, or
  with the storage volume shared over the network;
- attacks that require the signing secret, administrator access to
  LimeSurvey or root access to the server;
- denial of service by volume (many uploads, large files) that the reverse
  proxy's rate and body limits are meant to stop; see
  [Operations](docs/admin/operations.md#disk-protection).

## Operating Securely

The trust model, the secrets and the data each component holds are described
in the [Security Model](docs/admin/security-model.md); data protection topics
in [Privacy](docs/admin/privacy.md).
