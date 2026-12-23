# Architecture

For developers and maintainers. The system is deliberately small: a
LimeSurvey plugin with plain browser JavaScript and a
framework-free PHP upload service backed by the filesystem. No build step,
Composer runtime or database beyond LimeSurvey's own is involved.

## 1. System Boundary

LimeSurvey persists one scalar answer per recording question: a signed opaque
`file_reference`. Media goes directly from the respondent's browser to the
upload service and never enters LimeSurvey's database or upload folders.

| Layer | Responsibility |
| --- | --- |
| LimeSurvey plugin | recording questions ("Record the answer" on Short free text), response subject, upload grants, answer validation, configuration, assets, screen-out |
| Browser modules | devices, `MediaRecorder`, level meter, review/preview, upload, form guard |
| Upload service | authentication, validation, atomic storage, replacement, idempotency, retention |
| Recordings page (plugin) | researcher list, downloads, ZIP and deletion, gated by LimeSurvey survey permissions |

Traefik is an operator choice and not part of the protocol.

## 2. Repository Map

```text
plugin/MediaRecordingQuestion/
  MediaRecordingQuestion.php        LimeSurvey hooks and service wiring
  commands/MediaRecordingCommand.php  console: orphans (the work is in services/)
  helpers/                          small pure classes without LimeSurvey state
    QuestionVariant.php             audio/video variants, the "Record the answer" attribute and the two question themes
    RecordingAttributes.php         the recording question attributes
    QualityPresets.php              Standard/High presets, duration cap, size limit
    Environment.php                 MEDIA_RECORDING_* variables, the only configuration
    Signing.php                     secret rule, base64url, HMAC
    ByteFormat.php                  sizes for people (decimal units)
  services/
    QuestionContextResolver.php     which questions record, question context
    QuestionThemeInstaller.php      copies and registers the question types Audio/Video recording
    SurveySession.php               reads LimeSurvey's runtime survey session
    ResponseSubject.php             opaque response subject (binds uploads to a response)
    QuestionConfigBuilder.php       browser configuration per question
    RecorderShell.php               recorder markup (views/recorder-shell.html)
    UploadConfiguration.php         endpoint, secret, grant lifetime, admin client
    SignedUploadGrant.php           upload grant (JWT-like, HMAC-SHA256)
    SignedFileReference.php         verifies posted file references
    PostedRecordingValidator.php    validates posted answers before LimeSurvey
    TechnicalCheck.php              technical-check rules and screen-out
    AdminGrant.php                  admin grant for the Recordings page (MRQ-ADMIN)
    RecordingsClient.php            admin client of the upload service
    CurlTransport.php               its HTTP transport (streams downloads)
    RecordingsException.php         failed admin call with status and error code
    ServiceHealth.php               cached /health: limits, storage, retention
    SizeCheck.php                   expected size against the upload limit
    Retention.php                   retention notice for authors
    StorageGuard.php                storage status for the disk pause
    StorageIncident.php             once-per-incident bookkeeping
    StorageIncidentMail.php         mails about low storage (LimeMailer)
    ParticipantAdmission.php        refuses new participants while storage is paused
    QuestionEditorNotices.php       notices in the classic question editor
    OrphanCleanup.php               which recordings are orphans
    OrphanReferences.php            references the survey's responses still need
    StoredAnswers.php               saved references, also from encrypted answers
    ResponseArchives.php            response tables of earlier activations
    RecordingsController.php        Recordings page: permissions, list, downloads, deletion
    RecordingsQuery.php             list state: filters, sort, paging
    RecordingsPage.php              HTML of the Recordings page
    AssetRegistry.php               registers CSS/JS in load order
    AssetPublisher.php              publishes them under a name made of their contents
    Diagnostic.php                  privacy-safe warning log
  assets/src/js/                    browser modules, see section 6; the Recordings
                                    page script and the admin script
  assets/src/css/media-recording-question.css
  question-themes/                  question types Audio/Video recording (classic editor);
                                    only config.xml, fallback templates, preview picture
  locale/                           gettext translations of admin texts

upload-service/
  openapi.yaml                      HTTP contract
  php/
    public/index.php                entry point (with .htaccess)
    src/Application.php             routing, /health and the idempotent upload flow
    src/Admin/AdminApi.php          researcher routes (list, media, ZIP, delete, discard-replaced)
    src/Config.php                  environment configuration
    src/Readiness.php               configuration problems, /health readiness
    src/Log.php                     log lines with a fixed prefix and key=value fields
    src/Http/                       Request, Response, JsonResponse
    src/Security/                   AuthGuard (upload grants), AdminGrantGuard,
                                    SignedFileReference, Base64Url
    src/Service/                    UploadValidator, MediaProcessor (ffmpeg),
                                    RecordingLimits, UploadSizeLimits,
                                    RecordingStorage, MediaLayout,
                                    StorageStatus, IdempotencyStore, GrantUseStore,
                                    CleanupService, AtomicJsonStore, RecordingCatalog,
                                    ZipStreamWriter
    bin/cleanup.php                 retention cleanup command
    tests/                          service tests by topic, run.php runs them (zero dependencies)

deploy/                             Docker/Traefik and non-Docker examples
tests/browser/                      Playwright tests by topic plus support/recorder-fixture.js
tests/php/                          plugin tests by topic, run.php runs them (zero dependencies)
tests/api/                          upload-service HTTP tests
tests/integration/                  real LimeSurvey stacks (see testing.md)
tests/support/                      fixture steps shared by integration tests and the demo
tests/fixtures/media/               synthetic recordings for tests
```

## 3. LimeSurvey Integration

A recording question is a core `Short free text` question. Its answer input
is the only persistence source of truth, so exports and LimeSurvey's own
mandatory validation treat a recording like any scalar answer. Question
settings are plugin question attributes; endpoints, secrets, origins, storage
and limits are operator settings.

The plugin subscribes to three events, without core patches:

- `beforeQuestionRender`: for a recording question, add CSS classes and
  register its browser configuration. The response subject is re-read here because
  LimeSurvey has stored the previous page by now.
- `beforeSurveyPage`: register the configuration of every recording question
  of the survey as well, because LimeSurvey's render paths differ in hook
  timing. The browser ignores questions it does not render.
- `beforeControllerAction`: validate posted recording answers before
  LimeSurvey processes the page; in the question editor, register admin assets
  and show configuration problems.

The plugin question attribute `mrq_recording` ("Record the answer" =
`audio` / `video`) on a Short free text question with LimeSurvey's own theme
decides the variant; both editors edit it. In the classic editor authors can
instead choose the question types "Audio recording" / "Video recording":
question themes `mediarecording_audio` / `mediarecording_video` that extend
Short free text (`question-themes/`), fix the media and win over the
attribute, which counts only on the core theme (`QuestionVariant::fromTheme`,
`fromMarker`; `QuestionContextResolver` checks the theme first, without a
query). `QuestionThemeInstaller` copies and
registers them in LimeSurvey's user question theme directory on activation
and when the classic question editor opens, and skips that while a
fingerprint of the files is unchanged. Each theme repeats `mrq_recording`
with its own media as its only attribute, because LimeSurvey 7.13's settings
endpoint for the new editor fails on an extended theme without attributes.
The new editor cannot edit these themes (read-only, "not supported");
see [decisions/new-editor.md](decisions/new-editor.md).
`QuestionContextResolver::resolveVariantFromQuestionModel()` is the single
decision point for bootstrap, posted-answer validation and the Recordings
page. All recording settings are plugin attributes on Short free text
(`helpers/RecordingAttributes.php`, `newQuestionAttributes`). In the classic
editor `media-recording-admin.js` shows only "Record the answer" until a
question records. `beforeQuestionRender` replaces the answer HTML with the
recorder shell `views/recorder-shell.html` (`RecorderShell`), which the
browser tests render too.

Quality presets (`helpers/QualityPresets.php`): authors choose Standard or
High (`mrq_quality`); the builder turns that into capture constraints and
encoder bit rates (see the user guide), clamps the duration to the operator
cap and computes the browser's size limit. A question without a valid
preset uses Standard (`QualityPresets::ofQuestion`). The upload grant carries the preset as
`qp`. The browser sends `capture` (track `getSettings()`: sample rate,
channels, processing flags, width, height, frame rate) with each upload; the
service keeps only those keys (`UploadValidator::sanitizeCapture`) and shows
them in the admin list and `recordings.csv`.

Two LimeSurvey internals are isolated in `SurveySession`: the runtime session
key of a response (`responses_<sid>`, `SurveySession::key()`) and the answer
field name (`Q<qid>`, always obtained from `Question::getBasicFieldName()`).

LimeSurvey 7's render variables do not reliably expose the question ID, so
the shell may render without one. The browser binds it through
LimeSurvey's own container `id="question<qid>"`; the plugin configuration then
writes the correct IDs onto the shell.

## 4. Response Subject And Naming

The upload service never learns who a respondent is. A 256-bit HMAC-derived
**response subject** (`ResponseSubject`) binds grants and file references to
the current response: derived from the LimeSurvey response ID when it exists,
otherwise random, and stored in the survey session so it stays the same when
the response ID appears later. It comes only from LimeSurvey's runtime
session, never from request or query parameters. Raw LimeSurvey tokens,
panel or participant IDs and response IDs never appear in grants, paths,
service metadata, browser storage or logs.

Files are stored neutrally (see section 9) and named only at download:
`<response ID>_<question code>.<ext>`, or `no-response_<question code>_<reference ID>.<ext>`
for recordings no submitted response refers to. The plugin looks the response
IDs up in LimeSurvey (the response whose answer holds the reference) and
passes them with each download (`response_id`) or ZIP (`response_ids`); the
service builds the names in `RecordingCatalog::downloadName()`.

## 5. Upload Grants And File References

The grant is JWT-like: `base64url(header).base64url(payload).base64url(HMAC-SHA256)`
with a shared secret of at least 32 bytes. Version 2 (the only accepted
version) carries issuer and version, `iat`/`exp`/random `jti`, survey ID,
question ID and code, media type, the response subject, the quality preset
and optionally the previous saved reference. The browser treats it as opaque and sends it only as
`Authorization: Bearer`.

The service issues references of the form `rec_s1_<128-bit random>_<HMAC>`,
the HMAC covering version, reference base, survey, question and response
subject. Before LimeSurvey's mandatory check the plugin verifies every posted
recording answer; a value that fails becomes empty, so a forged required
answer turns into an ordinary "required" error.

A reference that does not verify for the current subject is still accepted
when it exactly equals the answer LimeSurvey already loaded into its session.
This covers respondents resuming in a new session (new subject) and answers
saved by earlier versions (unsigned or `rec_s0_`). Existing response values are
never rewritten.

For replacement, the exact `previous_ref` in a freshly issued grant is the
trusted bridge across secret rotation or a resumed session. A same-page chained
reference not named in the grant must carry a valid signature for the current
subject.

## 6. Browser Modules

The plugin registers the scripts in this order (`AssetRegistry::FRONTEND_SCRIPTS`);
each module uses only modules loaded before it and attaches itself to
`window.MediaRecordingQuestion`.

| Module | Responsibility |
| --- | --- |
| `i18n` | English and German texts, language fallback |
| `config` | merges plugin configuration, shell attributes and defaults |
| `dom` | exact shell lookup, element collection, notice and playback helpers, LimeSurvey's mandatory notice |
| `state-rules` | recorder states and pure rules: visible actions, validity, submit protection |
| `recorder` | MIME selection, constraints, `MediaRecorder` start with fallbacks, preview adapters |
| `level-meter` | Web Audio peak measurement, level bar, live silence hint |
| `upload-service` | HTTP contract and mapping of error codes to respondent guidance |
| `recovery-store` | same-tab recovery of saved and pending references |
| `technical-check` | technical-check rules and the end-study panel |
| `touch-safety` | arming delay for buttons that just appeared, in-page confirmation for Discard and Delete |
| `layout-debug` | optional layout panel for phones (`?mrqdebug=1`); uses no other module |
| `question` | the per-question controller: setup, state, cleanup; shares its helpers as `ControllerSupport` |
| `status-view` | controller extension: translated labels, status line, notices, technical-check panel |
| `capture` | controller extension: devices, countdown, `MediaRecorder`, timer and duration stop |
| `review` | controller extension: preview playback of a finished take |
| `answer` | controller extension: upload (also as retry), replacement, cancel, discard, deletion, the LimeSurvey answer field |
| `page-events` | controller extension: page left or hidden, question hidden by a condition, unload warning |
| `bootstrap` | creates controllers from the plugin configuration, guards the survey form |

Lifecycle:

- `Start` opens devices, waits until tracks deliver data (video: frames), runs a
  three-second countdown and starts `MediaRecorder`. The audio context for the
  level meter is created synchronously in the click: iOS only runs audio
  contexts created during a gesture.
- `Finish` leads to review; there is never an automatic upload. The recorded
  Blob takes the MIME type of the delivered data, because iOS Safari may write a
  different container than requested.
- Preview uses `preload="none"` and reloads for replay instead of seeking in
  unindexed WebM. Playback failures return to the previous review state and
  keep the recording. A play-attempt counter ignores late `play()` results.
- `Save` uploads with an Idempotency-Key; `credentials: "omit"` keeps
  LimeSurvey cookies away from the upload service. Error codes from the service
  map to translated guidance with a visible error code; after a failure `Save`
  is offered again only where retrying can help.
- During replacement the previous answer stays in the field until the new
  upload succeeds; cancellation or failure never erases a valid answer.
- Buttons are touch-safe (GitHub issue #2). Every action is its own element
  with a fixed label: `cancel`, `discard` and `delete` are separate, and Save
  is one `upload` element for the first attempt and for retries. The shell
  has a primary row with two fixed cells (the stylesheet assigns each action
  its cell; no state shows two actions of one cell) and a danger row below a
  divider for the three destructive actions, in the left cell, away from
  Finish and Save. The primary row keeps its height when empty, and notices
  are placed below the buttons, so neither moves them. Above the buttons,
  live camera and recorded take share one box in the camera's shape (set from
  the live stream, kept after Finish; iOS Safari needs the live element laid
  out again when the stream changes size at recording start, see
  `relayoutLivePreview`), video questions reserve the playback bar's row, and
  the level meter keeps its row once shown. `touch-safety` ignores pointer
  clicks (`event.detail > 0`) on a button for 400 ms after it became usable or
  changed its label; keyboard clicks (`detail === 0`) are never
  delayed. Discard and Delete confirm in an in-page `<dialog>` (Yes disabled
  for 500 ms, Keep focused, Escape keeps); browsers without `<dialog>` fall
  back to `window.confirm`. `tests/browser/touch-safety.spec.js` measures
  which button sits under a tapped point after each transition.
- On `pagehide` the controller releases devices, timers and listeners without
  changing answers. In the back/forward cache, unfinished preparation is reset
  to Start while finished takes remain reviewable. After a reload in the middle
  of an attempt the recorder starts again with a notice; an answer that was
  saved before stays.
- Conditions on the same page run only through LimeSurvey's own script, so
  saving and deleting call its `checkconditions`. When a condition hides the
  recorder (`relevance:off`), a running attempt ends and the devices are
  released; the form guard ignores hidden questions.

Every state change sets `data-mrq-state` on the question and dispatches a
bubbling `mrq:state` event from it (repeated transitions into the same state,
such as countdown ticks, are not announced). Its `detail` holds `questionId`,
`questionCode`, `media` (`audio` or `video`), `state`, `previousState` and
`durationMs` (active recording time of the current take). It is the stable
interface for other scripts on the page, for example an interaction logger
that records when the countdown, the recording, the stop and the save
happened; it carries no media, file references or participant data.

A task in the question text marked with class `mrq-prompt` is hidden by CSS
until the first take starts recording (the question root gets
`mrq-prompt-open`); it then stays visible, also after a reload with a saved
answer or when the browser cannot record. It is still part of the page
source, so it keeps people from preparing an answer, not a script that reads
the page.

The form guard blocks submitting only while a recording or operation is
unfinished; empty answers are left to LimeSurvey's mandatory validation.
Recovery data in session storage is scoped by response subject, survey and
question and never contains media, tokens or participant IDs.

### Sound check

While recording, the peak level is sampled every 50 ms. Five seconds without
any peak at or above -50 dBFS show a live hint; a finished take whose loudest
peak stays below -50 dBFS shows a warning. On ordinary questions saving remains
possible. An unavailable or suspended audio context reports "unknown", never
silence. The threshold reflects production data: silent recordings were
digital zero (-91 dB), while speech peaks far above -50 dBFS.

## 7. Technical Check And Screen-Out

A recording question with the setting "Use as technical check" only
saves a take of the configured minimum length (default 3 s) with audible
sound. After a proven technical failure the respondent may end the study:

| Failure | Proven after |
| --- | --- |
| browser cannot record, no device, media rejected by the service | 1 occurrence |
| silent take, unreadable device, device timeout, recorder error, no data | 2 occurrences |
| failed upload (network, server) | 3 occurrences |

Denied microphone access never counts. Ending submits `TECHFAIL:<reason>`
through LimeSurvey's own Next button. The plugin accepts that marker only on
technical-check questions (a forged marker only screens out its sender) and
marks the screen-out as pending. Once LimeSurvey has stored the answer (the
next question render), the plugin re-checks the stored value, ends the survey
session and redirects to the configured screen-out URL, or shows a closing
message. The response stays incomplete. The URL supports the same placeholders
as the survey end URL (`{PASSTHRU:...}`, expressions).

## 8. Upload API

The contract is [openapi.yaml](../../upload-service/openapi.yaml). Routes:
`GET /health` (non-sensitive readiness), `OPTIONS` (CORS preflight),
`POST /api/v1/recordings` (upload) and `POST /api/v1/recordings/delete`
(respondent deletion of the exact owned, active recording; a tombstone keeps
retries idempotent).

Upload processing:

1. exact-origin CORS check;
2. fail-closed configuration check and grant verification (version 2, header only);
3. multipart, duration, Idempotency-Key and replacement validation;
4. size limits and container inspection: the stored MIME type follows the
   detected container (WebM, Ogg, MP4/M4A, WAV, as allowed for the media type);
   every rejection is logged with reason, declared type, detected container,
   size and the first 16 bytes;
5. idempotency lock and grant-use reservation (10 uploads per grant by
   default; replays do not count);
6. atomic media and metadata commit, then marking a replaced recording as
   superseded.

After validation and inside the idempotent section, `MediaProcessor` remuxes
the upload with ffmpeg (`-f <detected demuxer> -protocol_whitelist file -map
0:a:0? [-map 0:v:0?] -c copy -map_metadata -1 -map_chapters -1 -fflags
+bitexact -fs <ceiling>`), probes the result with ffprobe (codecs, duration),
refuses unreadable files, unexpected codecs and durations above cap plus
tolerance, and hands the remuxed temporary file to `RecordingStorage`.
Metadata keeps `reported_duration_ms` and `upload_sha256`; the idempotency
hash uses the received bytes, so a retried request is answered without
running ffmpeg again. The remux is bit-exact, so the same input always gives
the same output.

Size ceilings per upload follow from the duration cap and the preset named
in the upload grant (`RecordingLimits`: cap x bit rate / 8 x 1.25 + 1 MiB;
Video High at 300 s = 120.5 MB); reported durations above the cap are refused
with `RECORDING_TOO_LONG`. PHP must accept
somewhat more so the application can answer with the intended error.

### Admin routes (Recordings page)

Design: [Recordings page design note](decisions/recordings-page.md).
`GET /api/v1/admin/surveys/{sid}/recordings`, `.../recordings/{ref}/media`,
`.../recordings.zip` and `POST .../recordings/{ref}/delete`, called only by the
plugin, server to server, after `Permission::hasSurveyPermission($sid,
'responses', 'read'|'delete')`. The admin grant has header type `MRQ-ADMIN`,
is signed with `HMAC-SHA256(secret, "MediaRecordingQuestion admin grant v1")`
instead of the secret, carries `aud: mrq-admin`, `ver: 1`, `sid`, `act`
(`list`, `download`, `delete`), `uid` and, for a single recording
(download, delete, discard replaced takes), `ref`, and lives 60 s (the
service accepts at most 300 s). The service refuses a grant whose `ref` does
not match the recording in the path, or that carries a `ref` for a list or
ZIP. Upload grants and admin grants are rejected by each other's
guard. Requests with an `Origin` header are refused. Downloads and the ZIP
stream from disk (`ZipStreamWriter`: stored entries, CRC from the file, ZIP64
when needed) and the plugin relays them chunk by chunk with the session
closed. The list and the ZIP's `recordings.csv` carry `deletion_due_at` from
`CleanupService::deletionDueAt()`, the rule the cleanup job applies.

## 9. Storage, State And Retention

Media and private state live in separate roots:

```text
/recordings/<survey>/<question>/<referenceId>.<ext>
/recording-state/{metadata,idempotency,grant-uses,locks}/
```

`MediaLayout` owns the layout, path encoding and root containment (no symbolic
links, no `..`). Media is staged next to its target and renamed atomically;
JSON state is written atomically under locks. Paths hold no respondent data;
the 22-character reference ID in the file name is the one in the LimeSurvey
answer (`rec_s1_<referenceId>_<HMAC>`).

A replaced recording is marked superseded (hidden from the admin list unless
`include_superseded=1`) until the response that names its replacement is
submitted: then the plugin's `afterSurveyComplete` handler calls `POST
/api/v1/admin/surveys/{sid}/recordings/{ref}/discard-replaced` for each
recording reference in the submitted row, and the service deletes the chain
of superseded takes behind it (`RecordingStorage::discardReplaced`, same
survey and question only, tombstone with `deleted_because_replaced_by`).
Upload and LimeSurvey's answer save are separate transactions, so nothing is
deleted before the final reference is stored. `mediarecording orphans`
catches leftovers. `/health` publishes `retention_days`; the plugin shows it
to authors (`Retention`).
Uploads are refused when free space after the file would fall below
`MEDIA_RECORDING_MIN_FREE_BYTES` (507). `StorageStatus` reports `ok`, `paused`
(below `MEDIA_RECORDING_MIN_FREE_GB`, never below the hard reserve) or `full`
on `/health` (`storage`; free bytes and thresholds only without proxy
forwarding headers). The plugin's `StorageGuard` reads it (cached 30 s) in
`beforeSurveyPage` and calls LimeSurvey's `renderExitMessage()` for new
participants of active surveys with recording questions; `StorageIncident`
remembers the incident in a value stored by LimeSurvey for the plugin (`storageIncident`) and mails each
address once through `LimeMailer`. `mediarecording orphans`
(`OrphanCleanup`) deletes recordings that no submitted, saved or archived
response refers to after `MEDIA_RECORDING_ORPHAN_HOURS`, through the admin
delete route.

`MEDIA_RECORDING_RETENTION_DAYS` is required. Cleanup (`bin/cleanup.php --once
[--dry-run]`, run periodically by the cleanup container) deletes recordings a
fixed number of days after upload (`created_at`), media without metadata by
file modification time, expired idempotency and grant records and stale locks.
Metadata written before 1.2 (`storage_key`, `absolute_file_path`) is still
resolved so old media is cleaned up as well.

## 10. Configuration

LimeSurvey (environment variables only):
`MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT`, `MEDIA_RECORDING_UPLOAD_SIGNING_SECRET`,
`MEDIA_RECORDING_UPLOAD_GRANT_TTL_SECONDS` (default 7200),
`MEDIA_RECORDING_SERVICE_INTERNAL_URL` (Recordings page; default: the upload
endpoint without `/api/v1/recordings`). Without a usable
secret and endpoint no grant is issued, respondents see that uploads are
unavailable and the question editor shows the problem.

Upload service, required: `MEDIA_RECORDING_UPLOAD_SIGNING_SECRET`,
`MEDIA_RECORDING_ALLOWED_ORIGINS`, `MEDIA_RECORDING_STORAGE_ROOT`,
`MEDIA_RECORDING_STATE_ROOT`, `MEDIA_RECORDING_RETENTION_DAYS`. Defaults:
`MEDIA_RECORDING_MAX_DURATION_SECONDS=300` (also in LimeSurvey), preset
bit-rate overrides (see the admin guide),
`MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT=10`, `MEDIA_RECORDING_MIN_FREE_BYTES=1073741824`,
`MEDIA_RECORDING_UPLOAD_TOKEN_LEEWAY_SECONDS=30`,
`MEDIA_RECORDING_CLEANUP_INTERVAL_SECONDS=86400`.

## 11. Where To Change What

| Change | Place | Tests to extend |
| --- | --- | --- |
| answer acceptance | `PostedRecordingValidator`, `SignedFileReference` | `tests/php/run.php` |
| session or LS version differences | `SurveySession`, `QuestionContextResolver` | `tests/php/answer-validation.php` |
| question settings | `RecordingAttributes`, `QuestionConfigBuilder`, `media-recording-admin.js` | `tests/php/recording-questions.php`, `quality-presets.php`, `tests/integration/classic-editor.cjs` |
| buttons, validity, submit guard | `media-recording-state-rules.js` | browser tests |
| recording lifecycle | `media-recording-question.js` and its extensions (`-capture`, `-review`, `-answer`, `-status-view`), `media-recording-recorder.js` | `recording-and-review.spec.js` |
| respondent texts | `media-recording-i18n.js` | the topic spec of the feature |
| upload limits, storage | upload-service `Config`, `UploadSizeLimits`, `Readiness`, `UploadValidator`, `RecordingStorage`, `MediaLayout` | `upload-service/php/tests/run.php`, `tests/api` |
| technical check | `TechnicalCheck.php`, `media-recording-technical-check.js` | `technical-check.spec.js`, plugin tests |
| Recordings page | `RecordingsController`, `RecordingsQuery`, `RecordingsPage`, `media-recording-recordings-page.js`, `RecordingsClient`; service `AdminApi`, `RecordingCatalog` | `tests/php/recordings.php`, upload-service tests, `tests/api`, `tests/integration/recordings-page.cjs` |

Principles: the LimeSurvey answer field stays the source of truth; trust
decisions stay on the server; add a regression test before changing behavior;
prefer small explicit modules over frameworks; never log or
package secrets, tokens, recordings or runtime state. Unexpected plugin
failures go to the `plugin.MediaRecordingQuestion` log category with operation
names and numeric IDs only.

Deliberate limits: filesystem storage only; no transcoding (only a lossless
remux) or malware scanning; no chunked upload or progress; no bundled single
sign-on or per-question recording permissions; no playback inside the
Recordings page.
