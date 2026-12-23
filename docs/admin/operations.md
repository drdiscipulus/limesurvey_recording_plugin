# Operations

Running the system after installation: how recording questions are set up,
what the media check does, how disk space is protected, how orphaned
recordings are removed, how researchers get access, and how secrets and
retention are handled. Settings are listed in the
[Configuration Reference](configuration.md).

## Recording Questions

A recording question is a core Short free text question with the question setting
**Record the answer**, or, in the classic editor, a question of the type
**Audio recording** / **Video recording** (see the
[survey author guide](../user/survey-authors.md#adding-a-recording-question)).
The plugin adds its settings to every Short free text question; the
classic editor shows only "Record the answer" until a question records.

The two question types are question themes (`mediarecording_audio`,
`mediarecording_video`) that the plugin copies into LimeSurvey's user
question theme directory (`upload/themes/question/`) and registers on
activation and whenever the classic question editor opens, if their files
changed. LimeSurvey's upload directory must therefore be writable by the web
server, as LimeSurvey needs anyway; if it is not, LimeSurvey's log gets a
warning from `plugin.MediaRecordingQuestion` and only the Short free text way
is available. Do not edit the copies: the plugin overwrites them. Uninstalling
them under Themes → Question themes is undone the next time the classic
question editor opens.

## Media Check (ffmpeg)

Every upload passes ffmpeg in the upload-service container before it is
stored:

- remux by stream copy: no re-encoding, so the quality is untouched; the
  first audio and (for video questions) the first video stream are kept,
  everything else (metadata such as titles or device names, chapters,
  attachments, the browser's writing-application tag) is dropped;
- the real duration is read from the file (browsers' WebM files carry none)
  and stored instead of the browser's value, which is kept as
  `reported_duration_ms`; recordings longer than the duration cap plus 3
  seconds are refused (`413 RECORDING_TOO_LONG`);
- files ffmpeg cannot read, or with unexpected codecs (allowed: Opus, Vorbis,
  AAC, MP3, FLAC, PCM; VP8, VP9, AV1, H.264, HEVC), are refused
  (`422 INVALID_MEDIA`); respondents are asked to record again.

The hash in the metadata, the Recordings page and `recordings.csv` describes
the stored file; `upload_sha256` keeps the hash of the received bytes.
ffmpeg runs without a shell, as the web server user, with the demuxer forced
to the detected container, only local files allowed, an output size limit and
a time limit (`MEDIA_RECORDING_FFMPEG_TIMEOUT_SECONDS`, default 60).

The image installs Debian's ffmpeg package at an exact version
(`FFMPEG_DEBIAN_VERSION` in `upload-service/php/Dockerfile`). When Debian
publishes a security update, the old version disappears from the mirror and
the build fails on purpose: raise the pin to the new version
(`apt-cache policy ffmpeg` in a `php:8.5-apache` container shows it) and
rebuild. ffmpeg adds about 600 MB to the image.
`MEDIA_RECORDING_MEDIA_PROCESSING=0` switches the check off (uploads are then
stored as received); `/health` reports a problem when it is on and
`MEDIA_RECORDING_FFMPEG` / `MEDIA_RECORDING_FFPROBE` (default
`/usr/bin/ffmpeg`, `/usr/bin/ffprobe`) are missing.

## Disk Protection

Recordings must not start when they cannot be stored, above all when
participants are paid (Prolific and similar). The upload service compares the
free space of the recordings volume with two thresholds:

| Free space | `/health` `storage.state` | Effect |
| --- | --- | --- |
| above `MEDIA_RECORDING_MIN_FREE_GB` (default 5) | `ok` | normal operation |
| below it | `paused` | new participants of surveys with recording questions see "This survey is temporarily unavailable" before the first question; participants already inside continue and upload normally |
| below `MEDIA_RECORDING_MIN_FREE_BYTES` (default 1 GiB) | `full` | uploads are refused (`507 INSUFFICIENT_STORAGE`); respondents see "storage is full, select Save again in a few minutes" and keep their take in the page |

Both are set on the upload service. The gap between them is the room for
participants who are inside when the pause starts: at the default 4 GB that
is about 33 full 5-minute Video High takes, or several hundred audio takes.
Raise `MEDIA_RECORDING_MIN_FREE_GB` for large video studies; `0` switches the
pause off.

The pause never changes a survey's settings (it stays active). LimeSurvey
asks the service at most every 30 seconds, so participants are admitted again
within a minute after space is freed. Who counts as "already inside": a
running survey session, a response ID, a returning access code with an
unfinished response, or loading a response saved with "Resume later". Survey
previews and surveys without recording questions are never paused. If the
service cannot be reached, participants are admitted (the uploads then fail
with their own message), so a short outage of the health check does not lock
out a study.

While the pause lasts, the survey's Recordings page shows a banner, and
LimeSurvey mails the site administrator (global setting "Default site admin
email") and the administrator of each affected survey (survey setting
"Administrator email") once per incident, using LimeSurvey's own email
settings. An incident ends when the service reports `ok` again. The free
space figures in `/health` are only shown to callers on the internal network;
through the proxy `/health` shows the state alone.

### Orphaned Recordings

Participants who leave a survey (return the study, close the tab) leave
recordings behind that no submitted response refers to. Remove them with a
daily cron job on the Docker host:

```bash
docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
  limesurvey php application/commands/console.php mediarecording orphans          # list
docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
  limesurvey php application/commands/console.php mediarecording orphans --apply  # delete
```

```cron
30 3 * * * docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands limesurvey php application/commands/console.php mediarecording orphans --apply >> /var/log/mrq-orphans.log 2>&1
```

A recording counts as orphaned when it is older than
`MEDIA_RECORDING_ORPHAN_HOURS` (default 48, set in the LimeSurvey container;
`--hours=N` overrides it, `0` switches the command off; `--sid=N` limits a
run to one survey) and none of these
holds its reference: a submitted response, an unfinished response saved with
"Resume later", an unfinished response with an access code (the participant
can come back with it), an unfinished response changed within the waiting
time (date stamps on), or an archived response table of the survey
(`old_responses_<survey ID>_*`, which LimeSurvey creates when a survey is
deactivated). Answers of questions with LimeSurvey's "Encrypted" setting are
decrypted for this comparison. If that fails, for example because LimeSurvey's
encryption keys are missing, the command deletes nothing in this survey, says
so and exits with status 1. It does the same when the upload service cannot be
reached. Only active surveys are checked; recordings of questions that no
longer exist are kept, and so are those of a deleted survey until retention
cleanup. Deleting a response in LimeSurvey therefore also removes its
recordings after the waiting time, and a response that met a full quota counts
as not submitted. Choose a longer waiting time when participants may take longer
than two days to finish (`--sid=123456` limits the command to one survey).

Grants and recordings are not tied to one LimeSurvey installation. Never
point a copy of the production LimeSurvey (staging restored from a dump) at
the production upload service with the same secret: its `orphans` job would
see older response tables and delete newer recordings.

Per-survey or per-participant storage quotas are not implemented; the
per-upload size ceilings, the upload limit per grant
(`MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT`) and the disk pause bound what a
single participant can store.

## Researcher Access: The Recordings Page

The plugin adds a **Recordings** button at the top of each survey's Responses
page and an entry in the Tools menu of the survey settings pages. (LimeSurvey
7.12's survey side menu is a fixed list that plugins cannot extend.) Access follows
LimeSurvey's own survey permissions, including permissions shared with users
and user groups; superadministrators and survey owners have it anyway:

| Permission on the survey | Allows |
| --- | --- |
| Responses: read | menu entry, list, single download, ZIP of all or one question |
| Responses: delete | additionally deleting a recording |

The page opens with the retention period (`MEDIA_RECORDING_RETENTION_DAYS` of the
upload service); authors also see it next to "Record the answer" and in the
classic question editor. Takes that respondents replaced by recording again
are not listed and are deleted when the response is submitted.

To give a researcher access, grant *Responses → View/read* on that survey in
the survey's permission settings. Nothing else is needed: no second account,
no shared password.

The page is built like LimeSurvey's Responses page (filter row, sortable
columns, action menu, selection with "Download selected as ZIP" and "Delete
selected", 5 to 500 rows per page, default 20; see the user guide). It lists
the active recordings with their LimeSurvey response ID (when the answer was
saved), question, upload time, size, duration and the date on which
retention cleanup deletes them. For sorting and filtering by response ID it
reads all recordings of the survey from the upload service (500 per request)
and the response IDs from LimeSurvey, then shows one page. Deleted recordings
are not listed; the upload service's log keeps every deletion with the
LimeSurvey user ID.
Texts follow the user's admin language (English, German, German informal;
`plugin/MediaRecordingQuestion/locale/`).

Downloads are named `<response ID>_<question code>.<ext>`; recordings without
a submitted response `no-response_<question code>_<reference>.<ext>`. The
upload service stores files neutrally (`<survey ID>/<question ID>/<reference>.<ext>`)
and does not know response IDs, so the plugin looks them up in LimeSurvey and
passes them with every download. It reads the survey's response table and the
archived tables of earlier activations, except archives whose response IDs
overlap with a newer table (the number would then stand for two
participants). ZIPs contain `recordings.csv` with file name, reference,
response ID and the recording details.

LimeSurvey fetches the data from the upload service server to server with a
60-second grant scoped to one survey and one action; the browser never talks
to the service's admin routes. LimeSurvey therefore needs
`MEDIA_RECORDING_SERVICE_INTERNAL_URL` (see the [Configuration Reference](configuration.md)) and network access to the
upload service. The upload service refuses admin requests sent by a browser.
Its log records each admin action with survey and LimeSurvey user ID.

## Replacing The Signing Secret

`MEDIA_RECORDING_UPLOAD_SIGNING_SECRET` signs upload grants, admin grants and
file references. Anyone who knows it can issue grants and read every
recording, so it lives only in the environment of the LimeSurvey and the
upload-service container (never in the repository, tickets or unencrypted
backups). Replace it after a suspected disclosure, when an administrator with
access leaves, or routinely:

1. Generate a new value: `openssl rand -hex 32`.
2. Put it into the environment file of **both** containers.
3. Restart both together: `docker compose ... up -d limesurvey media-recording-upload`.
4. Check `/health` of the upload service and open a survey's Recordings page.

Effects: respondents with an open survey page get "upload grant expired" on
their next save and continue after reloading the page. Saved answers stay
valid (LimeSurvey accepts a reference it already stored, and replacing it
works through the grant's previous reference). Recordings and the Recordings
page are unaffected.

## Admin Routes Stay Internal

The Recordings page calls the upload service's admin routes from the
LimeSurvey server over `MEDIA_RECORDING_SERVICE_INTERNAL_URL`. The Traefik
examples do not route `/mrq-upload/api/v1/admin` at all, and the service
refuses admin requests that carry proxy headers (`X-Forwarded-For`,
`Forwarded`) or a browser `Origin`. Set the internal URL to an address that
does not pass the proxy, for example `http://media-recording-upload`. Only if
that is impossible, set `MEDIA_RECORDING_ADMIN_ALLOW_PROXIED=1` on the upload
service and protect the path at the proxy yourself.

## Retention

The cleanup container runs `cleanup.php --once` at start and every
`MEDIA_RECORDING_CLEANUP_INTERVAL_SECONDS` (default one day). Check what it would
delete without deleting anything:

```bash
docker exec recordings-cleanup php /var/www/html/bin/cleanup.php --once --dry-run
docker logs --tail 5 recordings-cleanup
```

Files older than the retention period that are still present indicate that
cleanup is not running or the configured period is longer than intended.
See [Privacy](privacy.md) for backups.
