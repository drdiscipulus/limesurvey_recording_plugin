# Installation With Docker

A working installation has four parts:

- the `MediaRecordingQuestion` plugin inside LimeSurvey;
- the upload service (container `media-recording-upload`) with two
  persistent directories, `recordings` (media) and `recording-state`
  (private metadata);
- the retention cleanup (container `recordings-cleanup`); and
- the orphan cleanup, a daily cron job on the Docker host.

This guide uses Docker Compose and Traefik with the files in
[`deploy/ubuntu-traefik-limesurvey/`](../../deploy/ubuntu-traefik-limesurvey/).
For a server without Docker see [Installation Without Docker](installation-manual.md).
Every variable is explained in the [Configuration Reference](configuration.md);
tested versions are in the [Compatibility Matrix](compatibility.md).

## Requirements

- Docker Engine with the Compose plugin (`docker compose`).
- A running Traefik v3 with the Docker provider, attached to an external
  Docker network named `proxy`, with an HTTPS entrypoint named `websecure` on
  port 443 and a certificate resolver (for example Let's Encrypt). The Compose
  files publish no ports themselves: without Traefik nothing is reachable. See
  the [Traefik documentation](https://doc.traefik.io/traefik/getting-started/quick-start/).
- If your network has another name, add `name: <your-network>` under
  `networks: proxy:` at the end of each Compose file and change every
  `traefik.docker.network=proxy` label. If your entrypoint has another name,
  change every `entrypoints=websecure` label.
- If Traefik needs a certificate resolver per router, add
  `traefik.http.routers.<router>.tls.certresolver=<your resolver>` for the
  routers `ls-all` (new server only) and `mrq-upload`.
- Container names (`limesurvey`, `media-recording-upload`, ...) and router
  names are fixed. To run two instances on one host, rename them.
- **More time for uploads in Traefik.** Traefik ends every request that takes
  longer than 60 seconds to arrive. A respondent with a slow connection then
  never gets a large video through. Add this to Traefik's own static
  configuration (its `command:` in Docker Compose) and restart Traefik:

  ```text
  --entrypoints.websecure.transport.respondingTimeouts.readTimeout=30m
  ```

  In a `traefik.yml` the same setting is
  `entryPoints: websecure: transport: respondingTimeouts: readTimeout: 30m`
  (nested keys). It applies to the whole entrypoint; Traefik has no such
  setting per route. Thirty minutes are enough for the largest video at
  0.6 Mbit/s.
- A public host name for the survey with a valid TLS certificate. Browsers
  record only on HTTPS pages.
- Disk space for the study: about 20 MB per 5-minute standard video and up to
  120 MB per high-quality video.

Create the `proxy` network once if it does not exist yet:

```bash
docker network create proxy
```

## 1. Get The Files

Download `MediaRecordingQuestion-<version>.zip`,
`media-recording-deployment-<version>.zip` and `SHA256SUMS` from the
project's GitHub releases page (this guide is for 2.0.0 and later). Check and
unpack them:

```bash
sudo apt-get install -y unzip
sha256sum --check --ignore-missing SHA256SUMS
sudo mkdir -p /opt/limesurvey_recording_plugin
sudo unzip media-recording-deployment-<version>.zip -d /tmp/mrq
sudo cp -r /tmp/mrq/media-recording-deployment-<version>/. /opt/limesurvey_recording_plugin/
```

A clone of the repository at `/opt/limesurvey_recording_plugin` works the
same way. Build the plugin ZIP for step 5 in the clone with
`pwsh ./scripts/package-release.ps1` (needs
[PowerShell 7](https://learn.microsoft.com/powershell/scripting/install/install-ubuntu)
and git); the archives are written to `dist/`.

## 2. Choose The Setup

| Situation | Compose files |
| --- | --- |
| New server, no LimeSurvey yet | `docker-compose.limesurvey-with-media-recording.yaml` (LimeSurvey, MariaDB, upload service, cleanup) |
| LimeSurvey already runs with Docker Compose | your `docker-compose.yml` + `docker-compose.media-recording.yaml` + a small override for your LimeSurvey service (step 3b) |

The new-server file is a starting point. Add your own database backup, mail
settings and monitoring.

## 3a. New Server

```bash
mkdir -p /srv/limesurvey && cd /srv/limesurvey
cp /opt/limesurvey_recording_plugin/deploy/ubuntu-traefik-limesurvey/docker-compose.limesurvey-with-media-recording.yaml docker-compose.yml
cp /opt/limesurvey_recording_plugin/deploy/ubuntu-traefik-limesurvey/limesurvey-stack.env.example limesurvey-stack.env
chmod 600 limesurvey-stack.env
```

Edit `limesurvey-stack.env` and replace every `replace-...` value:

- `LIMESURVEY_PUBLIC_HOST`: the survey host name, for example
  `survey.example.org`;
- `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `ADMIN_USER`, `ADMIN_PASSWORD`;
- `ENCRYPT_*`: LimeSurvey's encryption keys. Generate them once and keep
  them: without them encrypted responses cannot be read. The command prints
  the five lines for the file (do not paste them anywhere else):

  ```bash
  docker run --rm --entrypoint php martialblog/limesurvey:7.12.1-261125-apache -r '$kp=sodium_crypto_sign_keypair(); printf("ENCRYPT_KEYPAIR=%s\nENCRYPT_PUBLIC_KEY=%s\nENCRYPT_SECRET_KEY=%s\nENCRYPT_NONCE=%s\nENCRYPT_SECRET_BOX_KEY=%s\n", bin2hex($kp), bin2hex(sodium_crypto_sign_publickey($kp)), bin2hex(sodium_crypto_sign_secretkey($kp)), bin2hex(random_bytes(24)), bin2hex(random_bytes(32)));'
  ```

- `MEDIA_RECORDING_PROJECT_ROOT`: `/opt/limesurvey_recording_plugin`;
- `MEDIA_RECORDING_UPLOAD_SIGNING_SECRET`: the output of
  `openssl rand -hex 32`. The example value is deliberately too short, so the
  service refuses to start uploads until you replace it;
- `MEDIA_RECORDING_RETENTION_DAYS`: days until recordings are deleted.

The other values have working defaults. Continue with step 4, using:

```bash
COMPOSE="docker compose --env-file limesurvey-stack.env"
```

## 3b. Existing LimeSurvey Stack

Work in the directory of your stack's `docker-compose.yml`. Relative paths in
all Compose files resolve from there, so `./recordings` and
`./recording-state` are created next to your `docker-compose.yml`.

**Variables.** Add these lines to the environment file your stack already
uses (usually `.env` next to `docker-compose.yml`, which Compose reads
automatically):

```bash
TZ=Europe/Berlin
LIMESURVEY_PUBLIC_HOST=survey.example.org
MEDIA_RECORDING_PROJECT_ROOT=/opt/limesurvey_recording_plugin
MEDIA_RECORDING_UPLOAD_SIGNING_SECRET=<output of: openssl rand -hex 32>
MEDIA_RECORDING_RETENTION_DAYS=30
```

Optional variables, with their defaults, are listed in
`limesurvey-stack.env.example` and the [Configuration Reference](configuration.md).
If you set `MEDIA_RECORDING_MAX_DURATION_SECONDS` or a preset bit rate, set
it in this file so both containers get the same value.

**Override for your LimeSurvey service.**
[`docker-compose.media-recording-limesurvey.yaml`](../../deploy/ubuntu-traefik-limesurvey/docker-compose.media-recording-limesurvey.yaml)
adds the plugin's environment variables and the `proxy` network to a service
named `limesurvey`. If your LimeSurvey service has another name, copy the file
next to your `docker-compose.yml`, rename the service, and use the copy in
the commands below.

What it does:

- The environment block is the plugin's whole configuration. There is no
  settings page in LimeSurvey.
- The upload service is attached only to the `proxy` network. LimeSurvey must
  be on the same network to reach `http://media-recording-upload` directly,
  which the Recordings page and the orphan cleanup need. Listing `default`
  keeps LimeSurvey on its database network. If your LimeSurvey service
  already lists its own networks, they stay; `proxy` is added.

Also check your existing stack:

- LimeSurvey's `/var/www/html/upload` must be on a volume. The plugin is
  installed there and is lost when the container is recreated otherwise.
- If your Traefik routers need a certificate resolver, add it for the upload
  route in the same override file:

  ```yaml
    media-recording-upload:
      labels:
        - "traefik.http.routers.mrq-upload.tls.certresolver=<your resolver>"
  ```

- The upload route has priority 220. If your LimeSurvey router has an
  explicit priority, keep it below 220.
- The rate limit (300 requests per minute and IP address, burst 100) counts per
  client IP. A lecture hall or lab often shares one address: raise
  `MEDIA_RECORDING_RATE_LIMIT_AVERAGE` and `MEDIA_RECORDING_RATE_LIMIT_BURST`
  if more than 100 respondents save a recording at the same moment. An
  environment file from version 2.2.0 or older still contains 30 and 10; change
  both.

Continue with step 4, using:

```bash
COMPOSE="docker compose -f docker-compose.yml \
  -f /opt/limesurvey_recording_plugin/deploy/ubuntu-traefik-limesurvey/docker-compose.media-recording.yaml \
  -f /opt/limesurvey_recording_plugin/deploy/ubuntu-traefik-limesurvey/docker-compose.media-recording-limesurvey.yaml"
```

## 4. Build And Start

```bash
$COMPOSE config --quiet
$COMPOSE build --pull
$COMPOSE up -d
```

`config --quiet` fails if a required variable is missing. On a new server
the first start installs LimeSurvey's database and takes about a minute
(`docker logs -f limesurvey` until Apache reports `resuming normal
operations`; a "Database version was not found" stack trace before the
installation is expected). Then log in at
`https://survey.example.org/index.php/admin` with `ADMIN_USER` and
`ADMIN_PASSWORD`.

The one-off
container `recording-storage-init` creates `recordings` and
`recording-state`, gives them to the web server user of the image (`33:33`)
and removes access for other users. On NFS, SELinux or with other user IDs,
set ownership or ACLs accordingly; never make the directories
world-writable.

Check:

```bash
curl --fail https://survey.example.org/mrq-upload/health
docker exec limesurvey curl --fail --silent http://media-recording-upload/health
curl --silent --output /dev/null --write-out '%{http_code}\n' \
  https://survey.example.org/mrq-upload/api/v1/admin/surveys/1/recordings
```

- The first two print JSON with `"status":"ready"`. If not, `"problems"`
  names the setting to fix.
- The second command proves LimeSurvey reaches the service internally.
  Replace `limesurvey` with your LimeSurvey container name.
- The third must not print `401` or `200`: the admin routes are not
  published through Traefik, so the request ends at LimeSurvey or Traefik.

## 5. Install The Plugin

1. In LimeSurvey: Configuration → Plugins → **Upload & install**, choose
   `MediaRecordingQuestion-<version>.zip`, click **Install** on the
   confirmation page, then open **…** in the plugin's row and choose
   **Activate**.
2. Open any question in the question editor. Missing or wrong settings are
   shown there as an error message.
3. Create a test survey as described in the
   [survey author guide](../user/survey-authors.md).

## 6. Orphan Cleanup Job

Respondents who leave a survey leave recordings without a submitted response.
The orphan cleanup deletes them after `MEDIA_RECORDING_ORPHAN_HOURS` (default
48). It runs LimeSurvey's console in the LimeSurvey container, so it is a
cron job on the Docker host, not a container.

List first, without deleting:

```bash
docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
  limesurvey php application/commands/console.php mediarecording orphans
```

Then install the daily job:

```bash
sudo tee /etc/cron.d/media-recording-orphans >/dev/null <<'EOF'
30 3 * * * root docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands limesurvey php application/commands/console.php mediarecording orphans --apply >> /var/log/mrq-orphans.log 2>&1
EOF
```

Replace `limesurvey` with your LimeSurvey container name. Which recordings
count as orphaned is described in
[Operations](operations.md#orphaned-recordings).

The retention cleanup needs no installation step: the `recordings-cleanup`
container runs once at start and then every
`MEDIA_RECORDING_CLEANUP_INTERVAL_SECONDS` (default one day).

## 7. Final Check

Record an audio and a video answer on a computer and on a phone, submit the
survey and open the survey's **Recordings** page (Responses page, or the
Tools menu). Download one file: it is named
`<response ID>_<question code>.<ext>`. The full checklist is in the
[survey author guide](../user/survey-authors.md#before-launching-a-study).

## Next Steps

- [Operations](operations.md): disk protection, the Recordings page, the
  media check, secret rotation and retention.
- [Updating](upgrade.md): plugin, upload service and LimeSurvey updates.
- [Troubleshooting](troubleshooting.md): error codes and logs.
