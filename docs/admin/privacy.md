# Privacy

This guide describes the data handled by the reference deployment. It is not a
substitute for the operator's ethics review, consent process, institutional data
protection assessment, or records policy. Roles, secrets, grants and the
incident runbook are in the [Security Model](security-model.md).

## Data Inventory

LimeSurvey stores the normal survey response plus one opaque signed reference
for each successfully uploaded recording. It does not store the recording
binary. A respondent screened out by a technical check has the answer
`TECHFAIL:<reason>` instead; recordings made during the check are stored like
any other recording and fall under the same retention.

The upload service stores:

- the media file under `/recordings`;
- private metadata under `/recording-state/metadata`;
- idempotency receipts, grant-use counters, and locks under
  `/recording-state`.

Respondents' browsers keep the saved file reference and short recovery
markers in `sessionStorage` (never recording bytes) until the tab is closed,
so a reload in the same tab does not lose a saved recording. LimeSurvey's
plugin settings hold the state of a current disk incident (start time and
which administrators were mailed), no participant data.

Private metadata holds survey and question ID, question code, an opaque
response subject (a keyed hash that binds re-recordings to the same response),
upload time, relative media path, size, MIME type, duration, the capture
settings and the replacement lineage. It holds no readable respondent data:
no LimeSurvey token, panel or participant ID, response ID or name, and no
absolute host path.

Media files are stored as
`<survey ID>/<question ID>/<random part of the reference>.<ext>`.
Readable names (`<response ID>_<question code>.<ext>`) are given only at
download, with the response ID LimeSurvey passes; whoever can browse the
storage volume sees no respondent identifiers. Matching a recording to a
panel or participant ID happens in LimeSurvey, through the response ID.

## Logs

The upload service writes one line per rejected request with status and error
code (`request rejected status=... code=...`). Rejected media additionally log
the reason, declared and detected format, size and the first 16 bytes of the
file in hex (`media rejected ... head=...`), which identify the container but
not the content. Application log lines contain no respondent IDs or
references. The web server's access log does contain IP addresses and user
agents; keep it only as long as needed for troubleshooting. All log sources
and where they are written are listed in the
[Security Model](security-model.md#logs); the project does not rotate or
delete logs itself.

## Metadata In Media Files

The upload service rewrites every recording's container without re-encoding
and drops all container and stream metadata (titles, device names, the
browser's writing-application tag) before storing it.

## Device Information

Each recording stores what the respondent's devices delivered: sample rate,
channel count, whether echo cancellation, noise suppression and gain control
were on, and for video width, height and frame rate. Device IDs, labels and
other browser data are discarded by the upload service. Researchers see these
values on the Recordings page and in `recordings.csv`.

## Access Model

Researchers reach recordings only through the survey's **Recordings** page in
LimeSurvey. Access is LimeSurvey's own: a user sees the recordings of a survey
when they may read its responses, and may delete a recording when they may
delete its responses. Revoking the survey permission or the LimeSurvey account
revokes access to the recordings at once; there are no shared credentials.

The page asks the upload service server to server, with a grant that lives 60
seconds and covers one survey and one action. Grants never reach a browser, a
URL or a log. The upload service logs each admin action with survey ID and
LimeSurvey user ID, which gives individual accountability.

Respondents receive no access to the Recordings page and no direct media URL.

## Retention And Deletion

`MEDIA_RECORDING_RETENTION_DAYS` is required and has no production default. Age is
counted from successful upload time, not survey completion. The cleanup job
runs at a fixed interval: the cleanup container in the Docker examples (at
start and then daily by default), a systemd timer or cron otherwise.

When a respondent re-records, only the take that ends up in the submitted
response is kept:

1. The new take is uploaded; the replaced one is marked superseded and no
   longer listed on the Recordings page or in ZIP/CSV exports, but its file
   still exists. Upload and LimeSurvey's saving of the answer are separate
   steps, so deleting earlier could leave a saved answer without its file.
2. When the response is submitted, LimeSurvey has stored the final reference.
   The plugin then asks the upload service to delete every take that the
   final one replaced (`afterSurveyComplete`). This happens before the end
   page is shown.
3. Responses that are never submitted, and replaced takes left over because
   step 2 failed (service briefly unreachable), are removed by
   `mediarecording orphans` after `MEDIA_RECORDING_ORPHAN_HOURS` (default
   48), or at the latest by retention cleanup.

After ordinary retention deletion, the short reference remains in LimeSurvey.
This preserves the response record but does not make the expired media
recoverable.

The Recordings page shows for every recording the date on which cleanup will
delete it (upload time plus the retention period, the same rule the cleanup job
applies) and highlights recordings with seven days or fewer left. The ZIP's
`recordings.csv` contains the same date.

Users with *Responses: delete* on a survey may delete a recording on the
Recordings page. The media is removed immediately; a tombstone remains until
retention cleanup. Deletion is irreversible unless a backup still contains the
file. Deleting media by hand on the server also works; cleanup later removes
the associated private state.

Deleting a whole survey in LimeSurvey does not delete its recordings: delete
them on the Recordings page first. Otherwise they stay on the server, without
a page that shows them, until retention cleanup.

Respondents can also explicitly delete their currently saved recording through
the authenticated deletion POST. Successful deletion removes that media file
immediately; private tombstone metadata remains until retention cleanup to make
retries safe. Superseded takes are deleted as described above. The browser
clears the answer only after confirmation and LimeSurvey saves that change on
normal page submission. Deletion is not broadcast to other tabs or resumed
sessions, and it does not remove backup copies.

## Backups And Restore

Back up these items together:

- LimeSurvey database and persistent upload directory;
- `/recordings`;
- `/recording-state`;
- deployment configuration and encryption material.

The project does not encrypt data at rest. Use encrypted disks for the live
storage and encrypt backup media; restrict backups at least as strongly as the
live server.
Define a separate backup-retention period: deleting a live recording does not
remove copies from older backups.

Test restore into an isolated environment. Restore matching media and state
snapshots together, verify ownership, start the upload service, check `/health`,
and confirm that known LimeSurvey references correspond to expected files.

## Routine Checks

- Monitor free disk space. Below `MEDIA_RECORDING_MIN_FREE_GB` (default 5 GB)
  new participants of recording surveys are paused and the administrators
  are mailed once; below `MEDIA_RECORDING_MIN_FREE_BYTES` uploads are refused
  (see [Disk Protection](operations.md#disk-protection)).
- Run `mediarecording orphans --apply` daily: recordings without a submitted
  response are deleted after `MEDIA_RECORDING_ORPHAN_HOURS` (default 48), so
  data of participants who left the study is not kept longer than needed.
- Review upload and cleanup failures without placing participant identifiers in
  central logs.
- After permission changes, check that a researcher sees the Recordings page
  of their surveys and nothing else.
- Test a real audio and video upload before every study launch.
- Confirm the retention period with each project owner, and check that cleanup
  actually runs: the oldest file under `/recordings` should not be older than
  the retention period plus one cleanup interval
  (`cleanup.php --once --dry-run`, see
  [Operations, Retention](operations.md#retention)).
- Watch the rejection lines in the upload-service log after a study launch; a
  cluster of one error code usually points to one browser or configuration
  problem.
- Monitor storage growth and rejected uploads. `MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT`
  limits one page grant, not one respondent: reloading can issue a fresh grant.
  Keep the reverse-proxy body/rate limits enabled and tune shared-IP behavior
  for the study rather than treating the grant limit as an abuse quota.
- Rotate the upload signing secret after suspected disclosure
  ([Replacing The Signing Secret](operations.md#replacing-the-signing-secret));
  active upload pages need to be reloaded.
- Remove former team members' LimeSurvey survey permissions; this also ends
  their access to recordings.

## Incidents And Participant Requests

For a suspected disclosure, restrict access first, preserve relevant
non-sensitive logs, rotate credentials, determine which media and backups were
affected, and follow institutional reporting requirements. The
[incident runbook](security-model.md#incident-runbook) lists the concrete
steps.

For withdrawal or erasure requests, find the LimeSurvey response (by the
participant ID kept in the survey) and its recordings on the Recordings page
(filter by response ID). Remove the live media and associated state, then
apply the institution's documented policy to LimeSurvey data and backup copies.
