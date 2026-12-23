# Configuration Reference

Both parts read their settings from environment variables only; there are
no settings to enter in LimeSurvey's interface. With Docker the variables go
into the `environment` section of each container (see
`deploy/ubuntu-traefik-limesurvey/limesurvey-stack.env.example`). Without
Docker they must reach PHP in the web server and in every scheduled job:
`SetEnv` (Apache with mod_php) or `env[...]` (php-fpm pool) for the web
server, and an environment file for the jobs (see
[Installation Without Docker](installation-manual.md)).

Where the table says **both**, LimeSurvey and the upload service must have
the same value: the plugin computes limits and signs grants with it, the
upload service enforces and verifies them. Invalid or out-of-range numbers
are ignored, not clamped: the default applies.

## LimeSurvey (Plugin)

| Variable | Default | Purpose |
| --- | --- | --- |
| `MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT` | none | Public URL the browser uploads to, e.g. `https://survey.example.org/mrq-upload/api/v1/recordings`. |
| `MEDIA_RECORDING_UPLOAD_SIGNING_SECRET` | none | **Both.** At least 32 unpredictable bytes (`openssl rand -hex 32`); signs upload grants, admin grants and file references. |
| `MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS` | `7200` (60–86400) | How long a survey page may stay open before uploads need a reload. The upload service refuses grants valid for more than 86400 seconds. |
| `MEDIA_RECORDING_SERVICE_INTERNAL_URL` | the endpoint without `/api/v1/recordings` | How the LimeSurvey server itself reaches the upload service (Recordings page, `/health`), e.g. `http://media-recording-upload`. Must not pass the reverse proxy. |
| `MEDIA_RECORDING_DISPLAY_TIMEZONE` | `UTC` | Time zone of the upload and deletion times on the Recordings page, as an IANA name such as `Europe/Berlin`. The column headers name the zone; an unknown name falls back to UTC. The service stores and exports UTC. |
| `MEDIA_RECORDING_MAX_DURATION_SECONDS` | `300` (10–3600) | **Both.** Longest recording for every quality preset. |
| `MEDIA_RECORDING_AUDIO_STANDARD_KBPS`, `MEDIA_RECORDING_AUDIO_HIGH_KBPS` | `48`, `128` | **Both.** Opus bit rates of the audio presets. |
| `MEDIA_RECORDING_VIDEO_STANDARD_HEIGHT` / `_FPS` / `_KBPS` | `360` / `24` / `500` | Video Standard capture size, frame rate and bit rate (**both** for `_KBPS`). |
| `MEDIA_RECORDING_VIDEO_HIGH_HEIGHT` / `_FPS` / `_KBPS` | `720` / `30` / `2500` | Video High capture size, frame rate and bit rate (**both** for `_KBPS`). |
| `MEDIA_RECORDING_ORPHAN_HOURS` | `48` (`0` = off) | Waiting time before `mediarecording orphans` deletes recordings that no submitted response refers to. |

## Upload Service

| Variable | Default | Purpose |
| --- | --- | --- |
| `MEDIA_RECORDING_UPLOAD_SIGNING_SECRET` | required | **Both.** See above; `/health` reports `503` if it is shorter than 32 bytes. |
| `MEDIA_RECORDING_ALLOWED_ORIGINS` | required | Comma-separated exact origins the survey is opened under, e.g. `https://survey.example.org`. |
| `MEDIA_RECORDING_RETENTION_DAYS` | required | Days after upload when the cleanup job deletes a recording. Shown to survey authors. |
| `MEDIA_RECORDING_STORAGE_ROOT` | `upload-service/php/var/recordings` | Media files (Docker examples: `/recordings`). |
| `MEDIA_RECORDING_STATE_ROOT` | `upload-service/php/var/state` | Private metadata, idempotency and lock files; must be separate from the media root (Docker examples: `/recording-state`). |
| `MEDIA_RECORDING_MAX_DURATION_SECONDS` and the preset bit rates | as above | **Both.** The size ceiling per upload follows from them (see [Recording Limits](#recording-limits)). |
| `MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT` | `10` | Uploads one survey page may make (re-recordings included). |
| `MEDIA_RECORDING_UPLOAD_TOKEN_LEEWAY_SECONDS` | `30` | Clock tolerance when checking grant times. |
| `MEDIA_RECORDING_MIN_FREE_GB` | `5` (`0` = off) | Below this free space new participants of recording surveys are paused (see [Disk Protection](operations.md#disk-protection)). |
| `MEDIA_RECORDING_MIN_FREE_BYTES` | `1073741824` (1 GiB) | Hard reserve: below it uploads are refused with `507`. |
| `MEDIA_RECORDING_MEDIA_PROCESSING` | on (`0` = off) | ffmpeg check and remux of every upload (see [Media Check](operations.md#media-check-ffmpeg)). |
| `MEDIA_RECORDING_FFMPEG`, `MEDIA_RECORDING_FFPROBE` | `/usr/bin/ffmpeg`, `/usr/bin/ffprobe` | Paths of the binaries. |
| `MEDIA_RECORDING_FFMPEG_TIMEOUT_SECONDS` | `60` (max 600) | Time limit per ffmpeg call. |
| `MEDIA_RECORDING_ADMIN_ALLOW_PROXIED` | off | `1` accepts admin requests that passed a proxy; only if LimeSurvey cannot reach the service directly. |

## Cleanup Job (Docker Examples Only)

| Variable | Default | Purpose |
| --- | --- | --- |
| `MEDIA_RECORDING_CLEANUP_INTERVAL_SECONDS` | `86400` | Pause between two runs of `bin/cleanup.php --once` in the cleanup container's loop. Without Docker, schedule `php bin/cleanup.php --once` with cron or a systemd timer instead. |

## PHP And Proxy Limits

The upload service's `php.ini` must accept the largest upload, and so must
every proxy in front of it. The examples use `upload_max_filesize = 195M`,
`post_max_size = 200M`, `max_execution_time = 120`, `memory_limit = 128M` and
Traefik's `maxRequestBodyBytes=209715200`. `/health` warns (`warnings`) when
PHP would refuse a preset's ceiling; proxy limits are invisible to it.

When many respondents save at the same moment, uploads wait in Apache's queue
until a worker is free. The image raises the queue to 4096 connections
(`apache.conf`), because uploads beyond Apache's default of 511 were cut off.
Without Docker, set `ListenBacklog 4096` in Apache's main configuration (not
in a virtual host) if you expect several hundred respondents at once.

## Recording Limits

Authors pick a quality preset per question (Standard or High) and a maximum
duration up to the operator cap. The upload grant names the preset; the
upload service enforces the cap (plus 3 seconds tolerance) and a size ceiling
per upload:

```text
ceiling = cap x preset bit rate / 8 x 1.25 + 1 MiB
```

| Preset | Bit rate | Ceiling at the default 300 s cap |
| --- | --- | --- |
| Audio Standard | 48 kbit/s | 3.3 MB |
| Audio High | 128 kbit/s | 7.0 MB |
| Video Standard | 500 + 48 kbit/s | 26.7 MB |
| Video High | 2500 + 48 kbit/s | 120.5 MB |

The largest ceiling (Video High, 120,486,076 bytes) must fit through every
layer. The Docker examples cap every request at 200 MB, with room to spare:
Traefik's `maxRequestBodyBytes` is 200 MiB and the upload service's PHP has
`upload_max_filesize = 195M`, `post_max_size = 200M`. Anything larger is
refused before the service reads it; below that the service enforces the
per-preset ceiling. If you raise the cap beyond about 7 minutes, raise these
too; `/health` lists a warning (`warnings`) for every preset whose ceiling
PHP would refuse. Proxy limits are invisible to the service, so check them
yourself.

Optional overrides (same values in both containers):
`MEDIA_RECORDING_AUDIO_STANDARD_KBPS` (48), `MEDIA_RECORDING_AUDIO_HIGH_KBPS`
(128), `MEDIA_RECORDING_VIDEO_STANDARD_HEIGHT` / `_FPS` / `_KBPS` (360 / 24 /
500), `MEDIA_RECORDING_VIDEO_HIGH_HEIGHT` / `_FPS` / `_KBPS` (720 / 30 /
2500).
