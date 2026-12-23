# Installation Without Docker

This guide installs the system on a server where LimeSurvey runs under Apache
or nginx with PHP.

> **Status:** this setup is documented and its example files were checked
> (the Apache configuration for syntax), but the project's own tests run with
> Docker. It should work as described; it has not yet been run end to end on
> a real server. Test it on a staging server first and report problems.

The example files are in
[`deploy/without-docker/`](../../deploy/without-docker/); every variable is
explained in the [Configuration Reference](configuration.md).

The result looks like this:

```text
Browser ──HTTPS──> public web server (LimeSurvey)
                     ├─ /              LimeSurvey
                     └─ /mrq-upload/   forwarded to 127.0.0.1:8081 (admin routes blocked)
LimeSurvey (PHP) ──> 127.0.0.1:8081   upload service (also for the Recordings page)
systemd / cron   ──> cleanup.php (retention), mediarecording orphans
```

## Requirements

| Component | Needs |
| --- | --- |
| LimeSurvey | 7 (tested with 7.12.1), PHP 8.2 or newer with the `curl` extension |
| Upload service | PHP 8.2 or newer (CLI and web); `proc_open` and `disk_free_space` must not be in `disable_functions`; `ffmpeg` and `ffprobe` |
| Web server | Apache 2.4 (mod_php or php-fpm) or nginx with php-fpm |
| Survey host | HTTPS with a valid certificate (browsers record only in a secure context) |
| Disk | room for the study: about 20 MB per 5-minute standard video, up to 120 MB per high-quality video |

The setup without Docker is not covered by the automated tests; see the
[Compatibility Matrix](compatibility.md) for what is tested. The examples
follow Debian and Ubuntu conventions (`www-data`, `a2enmod`,
`/etc/php/<version>/fpm/pool.d/`). On other distributions, translate the
user, paths and commands.

On Debian or Ubuntu, install ffmpeg with:

```bash
sudo apt install ffmpeg
```

## Paths And Names In The Examples

Replace these values in every file you copy:

| Value in the examples | Meaning |
| --- | --- |
| `/opt/limesurvey_recording_plugin` | unpacked deployment archive (or repository checkout) |
| `/var/www/limesurvey` | LimeSurvey installation directory |
| `/srv/media-recording/recordings`, `/srv/media-recording/state` | storage for media and private state |
| `www-data` | user of the web server or php-fpm pool |
| `/etc/php/8.3/...`, `php8.3-fpm` | your PHP version |
| `/run/php/media-recording-upload.sock` | php-fpm socket of the upload service |
| `survey.example.org` | public host name of the survey |
| `127.0.0.1:8081` | internal address of the upload service |

## 1. Get The Files

Download `MediaRecordingQuestion-<version>.zip`,
`media-recording-deployment-<version>.zip` and `SHA256SUMS` from the release
page, then:

```bash
sha256sum --check --ignore-missing SHA256SUMS
sudo unzip media-recording-deployment-<version>.zip -d /tmp/mrq
sudo mkdir -p /opt/limesurvey_recording_plugin
sudo cp -r /tmp/mrq/media-recording-deployment-<version>/. /opt/limesurvey_recording_plugin/
```

## 2. Storage

The upload service writes media and private state into two separate
directories outside every web root:

```bash
sudo mkdir -p /srv/media-recording/recordings /srv/media-recording/state
sudo chown -R www-data:www-data /srv/media-recording
sudo chmod -R u+rwX,g+rwX,o-rwx /srv/media-recording
```

## 3. Configuration Directory

The scheduled jobs read their settings from `/etc/media-recording`. The files
contain the signing secret, so only root and the web server user may read
them:

```bash
sudo install -d -m 750 -o root -g www-data /etc/media-recording
sudo install -m 640 -o root -g www-data \
  /opt/limesurvey_recording_plugin/deploy/without-docker/upload-service.env.example \
  /etc/media-recording/upload-service.env
sudo install -m 640 -o root -g www-data \
  /opt/limesurvey_recording_plugin/deploy/without-docker/limesurvey-plugin.env.example \
  /etc/media-recording/limesurvey-plugin.env
openssl rand -hex 32
```

Put the output of `openssl rand -hex 32` as
`MEDIA_RECORDING_UPLOAD_SIGNING_SECRET` into **both** files. In
`upload-service.env` also set the allowed origin and the retention period; in
`limesurvey-plugin.env` set the public upload URL. Keep
`MEDIA_RECORDING_MAX_DURATION_SECONDS` equal in both files.

PHP in the web server does not read these files. Steps 4 and 6 copy the same
values into the web server configuration.

## 4. Upload Service

Run the service as its own site on `127.0.0.1:8081`, with
`upload-service/php/public` as document root. Copy the values from
`/etc/media-recording/upload-service.env` into the web server configuration:
`SetEnv` lines (Apache with mod_php) or `env[...]` lines in a php-fpm pool.

**Apache.** Enable the modules and the site:

```bash
sudo a2enmod rewrite
# only with php-fpm instead of mod_php:
sudo a2enmod proxy_fcgi setenvif
sudo cp /opt/limesurvey_recording_plugin/deploy/without-docker/apache-upload-service.conf \
  /etc/apache2/sites-available/media-recording-upload.conf
sudoedit /etc/apache2/sites-available/media-recording-upload.conf
sudo a2ensite media-recording-upload
sudo apache2ctl configtest && sudo systemctl reload apache2
```

`public/.htaccess` routes all requests to `index.php` and passes the
`Authorization` header, so the site needs `AllowOverride All`
([`apache-upload-service.conf`](../../deploy/without-docker/apache-upload-service.conf)).
With php-fpm, use the pool below and the handler lines in that file.

**php-fpm (Apache or nginx).** Use a pool of its own:
[`php-fpm-upload-service.conf`](../../deploy/without-docker/php-fpm-upload-service.conf)
to `/etc/php/8.3/fpm/pool.d/media-recording-upload.conf`, then
`sudo systemctl reload php8.3-fpm`. The pool sets the settings and the PHP
upload limits.

**nginx.** [`nginx-upload-service.conf`](../../deploy/without-docker/nginx-upload-service.conf)
with the php-fpm pool above.

Check:

```bash
curl http://127.0.0.1:8081/health
```

It returns `"status":"ready"`. Otherwise `"problems"` names the setting to
fix (secret too short, no origin, storage not writable, ffmpeg missing).

## 5. Public Path /mrq-upload

Add the forwarding to the public HTTPS site of LimeSurvey:

- Apache: [`apache-limesurvey-proxy.conf`](../../deploy/without-docker/apache-limesurvey-proxy.conf);
  needs `sudo a2enmod proxy proxy_http`.
- nginx: [`nginx-limesurvey-proxy.conf`](../../deploy/without-docker/nginx-limesurvey-proxy.conf).

Both forward `/mrq-upload/` to `127.0.0.1:8081/`, accept request bodies up to
200 MB and **block `/mrq-upload/api/v1/admin`**. The admin routes serve the
Recordings page and must only be reached by LimeSurvey directly. Check:

```bash
curl --fail https://survey.example.org/mrq-upload/health
curl --silent --output /dev/null --write-out '%{http_code}\n' \
  https://survey.example.org/mrq-upload/api/v1/admin/surveys/1/recordings
```

The first returns `"status":"ready"`; the second returns `403` or `404`.

### Rate Limit

Limit upload requests per client IP if the survey is public. With nginx,
add to the `http` block:

```nginx
limit_req_zone $binary_remote_addr zone=mrq_upload:10m rate=300r/m;
```

and inside `location /mrq-upload/`:

```nginx
limit_req zone=mrq_upload burst=100 nodelay;
limit_req_status 429;
```

This matches the Docker example (300 requests per minute, burst 100). Apache
has no built-in per-IP request limit; use a module such as `mod_evasive` or
`mod_security`, or a rate-limiting proxy in front of Apache. Size the limit
for respondents who share one IP address (campus networks, labs, panel
providers).

## 6. Plugin In LimeSurvey

1. Upload and activate the plugin ZIP (Configuration → Plugins), or unpack
   the ZIP (its files are at the top level) into
   `/var/www/limesurvey/upload/plugins/MediaRecordingQuestion`, owned by the
   web server user, and activate the plugin.
2. Copy the values from `/etc/media-recording/limesurvey-plugin.env` into
   LimeSurvey's web server. The plugin reads environment variables only:
   - Apache with mod_php: `SetEnv` lines in LimeSurvey's virtual host, see the
     end of [`apache-limesurvey-proxy.conf`](../../deploy/without-docker/apache-limesurvey-proxy.conf);
   - php-fpm: `env[...]` lines in LimeSurvey's pool, see
     [`php-fpm-limesurvey.conf`](../../deploy/without-docker/php-fpm-limesurvey.conf).

   Then reload Apache or php-fpm. `MEDIA_RECORDING_ORPHAN_HOURS` is needed
   only in the file, because only the orphan job reads it.
3. Open a question in the question editor. Missing or wrong settings are
   shown there as an error message.
4. After every replacement of plugin files, flush published assets:

   ```bash
   cd /var/www/limesurvey && sudo -u www-data php application/commands/console.php flushassets
   ```

## 7. Scheduled Jobs

Two jobs run once a day:

| Job | What it does | Example |
| --- | --- | --- |
| Retention cleanup | deletes recordings older than `MEDIA_RECORDING_RETENTION_DAYS` | [`media-recording-cleanup.service`](../../deploy/without-docker/media-recording-cleanup.service) and `.timer` |
| Orphan cleanup | deletes recordings no submitted response refers to | [`media-recording-orphans.service`](../../deploy/without-docker/media-recording-orphans.service) and `.timer` |

Try both first without deleting:

```bash
sudo -u www-data sh -c 'set -a; . /etc/media-recording/upload-service.env; set +a; php /opt/limesurvey_recording_plugin/upload-service/php/bin/cleanup.php --once --dry-run'
sudo -u www-data sh -c 'set -a; . /etc/media-recording/limesurvey-plugin.env; set +a; cd /var/www/limesurvey && YII_CONSOLE_COMMANDS=/var/www/limesurvey/upload/plugins/MediaRecordingQuestion/commands php application/commands/console.php mediarecording orphans'
```

With systemd (adapt the paths in the `.service` files first):

```bash
sudo cp /opt/limesurvey_recording_plugin/deploy/without-docker/media-recording-*.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now media-recording-cleanup.timer media-recording-orphans.timer
systemctl list-timers 'media-recording-*'
```

With cron instead (in the crontab of the web server user,
`sudo crontab -u www-data -e`):

```cron
15 3 * * * set -a; . /etc/media-recording/upload-service.env; set +a; php /opt/limesurvey_recording_plugin/upload-service/php/bin/cleanup.php --once
30 3 * * * set -a; . /etc/media-recording/limesurvey-plugin.env; set +a; cd /var/www/limesurvey && YII_CONSOLE_COMMANDS=/var/www/limesurvey/upload/plugins/MediaRecordingQuestion/commands php application/commands/console.php mediarecording orphans --apply
```

## 8. Check The Installation

Follow the checks in the [survey author guide](../user/survey-authors.md#before-launching-a-study):
record an audio and a video answer on a computer and a phone, submit the
survey, and open the survey's Recordings page. Then read
[Operations](operations.md) for disk protection, secret rotation and
backups, and [Troubleshooting](troubleshooting.md) for error codes and logs.

## Differences From The Docker Setup

The [Docker setup](installation-docker.md) does the same with containers.
Without Docker you are responsible for:

- updating PHP and ffmpeg through the operating system (the Docker image pins
  ffmpeg 7.1 from Debian 13; other ffmpeg versions are not tested);
- the rate limit (Traefik labels in the Docker example);
- keeping the settings in the web server configuration and in
  `/etc/media-recording/*.env` identical.
