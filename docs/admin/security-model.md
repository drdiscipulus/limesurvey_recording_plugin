# Security Model

Who may do what, which secret protects which action, which data exists where,
and what to do when something goes wrong. Data protection topics (legal
basis, participant requests, backups) are in [Privacy](privacy.md); daily
operation is in [Operations](operations.md); every setting is in the
[Configuration Reference](configuration.md).

## Components And Data Flow

```mermaid
flowchart LR
  B["Respondent's browser"]
  R["Researcher's browser"]
  P["Reverse proxy (HTTPS)"]
  LS["LimeSurvey + plugin"]
  DB[("LimeSurvey database<br/>answer = rec_s1_... reference")]
  US["Upload service"]
  ST[("Storage volume<br/>media + private metadata")]
  B -->|"survey pages; upload grant in the page"| P
  P --> LS
  B -->|"POST /mrq-upload/api/v1/recordings<br/>media + upload grant"| P
  P -->|"/mrq-upload (admin routes not routed)"| US
  R -->|"Recordings page (LimeSurvey login)"| P
  LS --- DB
  LS -->|"internal network only:<br/>/api/v1/admin/... with admin grant"| US
  US --- ST
```

The respondent's browser talks to LimeSurvey and to the public upload route.
Researchers only talk to LimeSurvey; LimeSurvey fetches recordings from the
upload service server to server and relays them.

## Roles

| Role | What they can do | Controlled by |
| --- | --- | --- |
| Respondent | Record, upload, replace and delete their own current recording while the survey page is open. Never sees other recordings, never gets a media URL. | The upload grant in their survey page and the signed reference of their answer. |
| Survey author | Mark Short free text questions as recording questions, choose quality and technical check. Sees the retention period. Does **not** get access to recordings through this role. | LimeSurvey survey content permissions. |
| Researcher | Open the survey's Recordings page: list, download, ZIP (*Responses: read*); delete recordings (*Responses: delete*). | LimeSurvey survey permissions, checked by the plugin on every request. Survey owners and superadministrators have them anyway. |
| Administrator | Holds the signing secret, the servers and the storage volume. Can read and delete every recording. | Server access; not limited by the project. |

Revoking a LimeSurvey permission or account ends a researcher's access to the
recordings at once; there are no separate accounts or shared passwords.

## The Signing Secret

`MEDIA_RECORDING_UPLOAD_SIGNING_SECRET` (at least 32 bytes; generate with
`openssl rand -hex 32`) is shared by the plugin and the upload service. It
signs:

- upload grants (HMAC-SHA256 with the secret);
- signed file references `rec_s1_...` (bound to survey, question and
  response subject);
- the response subject (an HMAC of survey and response ID, or of a random
  value before the response exists);
- admin grants (HMAC-SHA256 with a key derived from the secret).

Whoever knows the secret can upload into any survey and read and delete every
recording. It must be identical in both places and is kept only in the
environment:

| Deployment | LimeSurvey side | Upload-service side |
| --- | --- | --- |
| Docker example | `limesurvey-stack.env` next to the Compose file | the same file |
| Without Docker | LimeSurvey's Apache virtual host (`SetEnv`) or php-fpm pool (`env[...]`), and `/etc/media-recording/limesurvey-plugin.env` for the orphan job | the upload service's virtual host or php-fpm pool, and `/etc/media-recording/upload-service.env` for the cleanup job |

Never put it in the repository, tickets, chat or unencrypted backups. Make the
environment files readable only by root and the service user.

## Grants

| | Upload grant | Admin grant |
| --- | --- | --- |
| Issued by | the plugin, when it renders a recording question | the plugin, after the LimeSurvey permission check of the current request |
| Travels to | the respondent's browser (in the survey page) | the upload service only, server to server; never to a browser, URL or log |
| Authorizes | uploading to one survey, question and media type for one response subject, with the author's quality preset; replacing the recording named in the grant; deleting the respondent's own current recording | one action (`list`, `download` or `delete`) on one survey; a grant for a single recording (download, delete, discard replaced takes) also names that recording and covers no other |
| Lifetime | `MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS`, default 7200 s, 60 s to 86400 s; the service refuses grants valid longer than 86400 s | 60 s; the service refuses grants valid longer than 300 s |
| Further limits | `MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT` uploads (default 10; idempotent retries do not count); exact-origin CORS (`MEDIA_RECORDING_ALLOWED_ORIGINS`) | refused when the request has an `Origin` header or passed a proxy (below) |

Both grants allow 30 s clock skew (`MEDIA_RECORDING_UPLOAD_TOKEN_LEEWAY_SECONDS`).
The two kinds cannot stand in for each other: different header type, key and
audience. Neither is single-use: within its lifetime a grant can be sent
again. For an admin grant that means at most 60 seconds, for the same survey,
the same action and, for a single recording, the same recording; the grant
travels only between the LimeSurvey server and the service on the internal
network. Making grants single-use would need shared state in the service and
was not considered worth it for this risk. The upload limit per grant bounds mistakes and replays, not what one
respondent can store, because reloading the page issues a new grant; keep
body and rate limits at the reverse proxy.

## Admin API Isolation

The admin routes (`/api/v1/admin/...`) serve the Recordings page and the
orphan job. They are protected three ways:

1. The proxy examples do not route `/mrq-upload/api/v1/admin` to the service.
2. The service refuses admin requests that carry `X-Forwarded-For` or
   `Forwarded` (`403 ADMIN_PROXIED_REQUEST_REFUSED`), unless
   `MEDIA_RECORDING_ADMIN_ALLOW_PROXIED=1` is set, and refuses every admin
   request with an `Origin` header (`403 ADMIN_BROWSER_REQUEST_REFUSED`).
3. Every request needs a valid admin grant for exactly that survey and
   action.

LimeSurvey reaches the service at `MEDIA_RECORDING_SERVICE_INTERNAL_URL`, an
address on the internal network that does not pass the proxy. Set
`MEDIA_RECORDING_ADMIN_ALLOW_PROXIED=1` only when that is impossible, and then
restrict the path at the proxy yourself. `/health` through the proxy shows
only non-sensitive state; free disk space and configuration warnings are
shown only to direct (internal) callers.

## Logs

| Source | Where | Content |
| --- | --- | --- |
| Upload service | PHP error log: `docker logs media-recording-upload` in the Docker examples, otherwise the error log of the web server or php-fpm pool that runs the service | lines starting with `[MediaRecordingUpload]`: rejected requests (status, error code), rejected media (reason, declared and detected format, size, first 16 bytes in hex), media check failures, and one `admin` line per admin action with action, survey ID, LimeSurvey user ID and number of recordings. No grants, secrets, respondent identities or file names. |
| Cleanup job | stdout of `cleanup.php` (`docker logs recordings-cleanup`, or the systemd journal) | counts per category as JSON |
| Orphan job | stdout of `mediarecording orphans` (cron log file or systemd journal) | survey and question IDs, references, upload times and sizes of orphaned recordings |
| Plugin | LimeSurvey's application log, category `plugin.MediaRecordingQuestion` | warnings with operation name, exception class and survey/question IDs |
| Web servers and proxy | their access logs | IP addresses, user agents and request paths; admin request paths contain survey IDs and references |

The project does not rotate or delete logs. Set the retention in Docker's
logging driver, journald or logrotate according to your institution's
policy, and keep access logs only as long as you need them for
troubleshooting.

## Data Inventory

| Data | Where | Contains | Removed |
| --- | --- | --- | --- |
| Recording files | storage root (`/recordings` in Docker), `<survey ID>/<question ID>/<random part of the reference>.<ext>` | the audio or video, remuxed without container metadata | by retention cleanup, researcher or respondent deletion, the orphan job, or at submission for replaced takes |
| Private metadata | state root (`/recording-state/metadata`), one JSON file per recording | survey and question ID, question code, response subject (opaque HMAC), upload time, path, size, MIME type, durations, hashes, device capture settings, replacement lineage, status | with the recording by retention cleanup |
| Tombstones | the same metadata file with status `deleted` | as above, plus the deletion time; no media | by retention cleanup (counted from the upload time) |
| Idempotency receipts, grant-use counters, locks | state root | grant IDs, counts, upload results | by retention cleanup; grant counters after the grant expires |
| LimeSurvey answer | the survey's response table, column of the recording question | the signed reference `rec_s1_...`, or `TECHFAIL:<reason>` after a failed technical check | with the response, by LimeSurvey; the reference stays after the media expired |
| Storage incident | LimeSurvey plugin setting `storageIncident` (plugin settings table) | start time of the current disk incident and which administrators were mailed | when the upload service reports `ok` again |
| Browser recovery data | the respondent's `sessionStorage`, keys starting with `mrq:` and scoped to survey, question and response subject | saved file reference, pending replacement, an "unsaved attempt" marker; never recording bytes | by the browser when the tab is closed; the recorder updates or clears the entries as the answer changes |

The upload service stores no LimeSurvey token, participant or panel ID,
response ID or name. Readable file names (`<response ID>_<question code>.<ext>`)
are produced only at download, from response IDs LimeSurvey passes. See
[Privacy](privacy.md#data-inventory) for the full description.

## Encryption At Rest

The project does not encrypt recordings, metadata or state. Use encrypted
disks or volumes for the storage and state roots, the LimeSurvey database and
all backups (for example LUKS or encrypted cloud volumes), and restrict the
directories to the service user (the Docker examples set mode `2770`).

## Retention And Clean-Up

- **Retention:** `cleanup.php --once`, run by the cleanup container or a
  systemd timer, deletes recordings `MEDIA_RECORDING_RETENTION_DAYS` after upload,
  together with their metadata, tombstones and expired state.
- **Replaced takes:** deleted when the response is submitted.
- **Orphans:** `mediarecording orphans --apply`, run daily from cron or a
  systemd timer, deletes recordings that no submitted or resumable response
  refers to after `MEDIA_RECORDING_ORPHAN_HOURS` (default 48).

Details: [Operations, Retention](operations.md#retention) and
[Orphaned Recordings](operations.md#orphaned-recordings). Deletion does not
reach backups.

## Incident Runbook

### Signing Secret Leaked

1. Generate a new secret: `openssl rand -hex 32`.
2. Replace it in **every** place listed under
   [The Signing Secret](#the-signing-secret), on both sides.
3. Restart LimeSurvey (or its PHP pool) and the upload service together.
4. Check `/health` of the upload service and open a survey's Recordings page.

Old upload and admin grants stop working at once; respondents with an open
page reload it and continue. Saved answers stay valid. Then review the
upload-service log for `admin` lines with unexpected user IDs or times and
for uploads into unexpected surveys. Steps and effects:
[Operations, Replacing The Signing Secret](operations.md#replacing-the-signing-secret).

### Disk Full

1. Check `/health` from the LimeSurvey server: `storage.state` is `paused`
   (new participants are held back) or `full` (uploads refused with `507`).
2. Free space: confirm cleanup runs (`cleanup.php --once --dry-run`), run
   `mediarecording orphans` and then with `--apply`, ask researchers to
   download and delete what they no longer need, or enlarge the volume.
3. Participants are admitted again within a minute after the state returns
   to `ok`; the incident mail is sent again only for a new incident.

See [Operations, Disk Protection](operations.md#disk-protection).

### Suspected Unauthorized Download

1. Search the upload-service log for `[MediaRecordingUpload] admin
   action=download` and `action=list` lines of the survey; they name the
   LimeSurvey user ID.
2. Check that user's survey permissions and account in LimeSurvey; revoke
   them if needed. This ends access immediately.
3. Search for `admin grant rejected` lines and for admin requests in the
   upload service's access log from addresses other than the LimeSurvey
   server. If grants may have been forged or the internal network is not
   trusted, rotate the secret as above.
4. Check that the proxy does not route `/mrq-upload/api/v1/admin` and that
   `MEDIA_RECORDING_ADMIN_ALLOW_PROXIED` is not set.
5. Follow your institution's reporting duties; see
   [Privacy, Incidents](privacy.md#incidents-and-participant-requests).

A vulnerability in this project is reported as described in
[SECURITY.md](../../SECURITY.md).
