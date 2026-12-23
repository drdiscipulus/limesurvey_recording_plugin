# Troubleshooting

Respondents see an error code with every upload problem. The upload service
writes one log line per rejected request, prefixed with
`[MediaRecordingUpload]`. What the lines contain is described in
[Privacy](privacy.md#logs).

## Error Codes

| Code / status | Meaning |
| --- | --- |
| `UNAUTHORIZED` 401 | missing, altered or mismatched grant or secret |
| `UPLOAD_GRANT_EXPIRED` 401 | the page was open longer than the grant lifetime; reload |
| `ORIGIN_NOT_ALLOWED` 403 | survey opened under a host name missing from `MEDIA_RECORDING_ALLOWED_ORIGINS` |
| `REPLACEMENT_CONFLICT` 409 | conflicting replacement or idempotency key |
| `FILE_TOO_LARGE` 413 | browser, proxy, PHP or application size limit |
| `RECORDING_TOO_LONG` 413 | longer than `MEDIA_RECORDING_MAX_DURATION_SECONDS` plus 3 seconds |
| `RECORDING_DELETED` 409, `IDEMPOTENCY_CONFLICT` 409 | the page is older than the saved answer, for example in a second tab; reload |
| `UNSUPPORTED_MEDIA_TYPE` 415 | the browser declared a type that is not allowed |
| `INVALID_MEDIA` 422 | empty file, unknown container or unexpected codec; the log line `media rejected reason=... head=...` shows what the browser sent |
| `GRANT_UPLOAD_LIMIT` 429 or proxy 429 | upload limit per page or proxy rate limit |
| `MEDIA_CHECK_UNAVAILABLE` 503 | ffmpeg could not run or took too long, usually an overloaded server; the respondent can save again |
| `INSUFFICIENT_STORAGE` 507 | free space below the configured reserve, or no space for temporary files (`/tmp` of the service) |
| no code, large files or slow connections only, after 60 seconds | Traefik's read timeout; see the [requirements](installation-docker.md#requirements) |
| `SERVICE_NOT_READY`, `STORAGE_UNAVAILABLE` 503 | configuration problem or a storage directory that is missing or not writable; `/health` lists it |
| `/health` 503 | configuration or storage problem; the response lists it |

A log line `declared MIME type corrected` is normal: the browser (typically
iOS Safari) declared a different type than the container it wrote, and the
service stored the detected format.

A download named `no-response_...` belongs to no submitted response: the
respondent recorded but did not finish the survey, or the answer was replaced.
The orphan cleanup removes such recordings after the waiting time. If the
survey was deactivated and activated again, recordings of the earlier run are
also named this way, because response IDs start again from 1: download them
before the survey is activated again, or match them by the reference in
`recordings.csv` and LimeSurvey's archived responses.

If the question editor shows a configuration error, or a recording question
shows a plain text field, check the plugin's environment variables in
LimeSurvey's web server or container (see the
[Configuration Reference](configuration.md)) and that "Record the answer" is
set on a Short free text question with the default question theme.

## Where The Logs Are

The upload service logs with PHP's `error_log()`. Its lines go wherever PHP's
`error_log` setting points; with the default (unset) setting:

| Setup | Upload service | Retention cleanup | Orphan cleanup |
| --- | --- | --- | --- |
| Docker | `docker logs media-recording-upload` | `docker logs recordings-cleanup` | `/var/log/mrq-orphans.log` (cron example) |
| Apache with mod_php | Apache's error log, Debian/Ubuntu: `/var/log/apache2/error.log` (the example virtual host has no `ErrorLog` of its own) | `journalctl -u media-recording-cleanup` (systemd) or cron mail | `journalctl -u media-recording-orphans` or cron mail |
| php-fpm with nginx | nginx's error log (`FastCGI sent in stderr: "[MediaRecordingUpload] ..."`), Debian/Ubuntu: `/var/log/nginx/error.log` | as above | as above |
| php-fpm with Apache | Apache's error log | as above | as above |

If `error_log` is set in `php.ini` or in the pool
(`php_admin_value[error_log]`), the lines are in that file instead. The web
server's access log shows every request with its status code.

Examples:

```bash
docker logs --since 1h media-recording-upload 2>&1 | grep -E 'MediaRecordingUpload|POST /api'
sudo grep MediaRecordingUpload /var/log/apache2/error.log | tail -n 50
sudo grep MediaRecordingUpload /var/log/nginx/error.log | tail -n 50
journalctl -u media-recording-cleanup -u media-recording-orphans --since today
```

The cleanup prints a JSON summary on standard output and errors prefixed with
`[MediaRecordingCleanup]` on standard error. The orphan command prints one
line per recording and a summary.

LimeSurvey-side problems of the plugin (Recordings page, mails) are logged
by LimeSurvey under the category `plugin.MediaRecordingQuestion`, if
LimeSurvey's own logging is enabled.

For updates and rollback see [Updating](upgrade.md).
