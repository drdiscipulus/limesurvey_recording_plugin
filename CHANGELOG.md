# Changelog

All notable changes to this project are documented here. The project follows
semantic versioning for the plugin, upload service, and release artifacts.
This repository starts with 2.0.0; the entries for 1.x describe releases that
are not published here.

## 2.2.2 - 2026-12-23

### Fixed

- The deployment ZIP of 2.2.1 lacked `upload-service/php/apache.conf`, so the
  upload service image could not be built from it. Nothing else changed; coming
  from 2.2.0 or older, read the notes for 2.2.1 below.

## 2.2.1 - 2026-12-23

Update from 2.x soon: the first three fixes affect every survey with many
recordings, every survey that is activated a second time and every recording
question with LimeSurvey's "Encrypted" setting.

**After the update,** raise Traefik's read timeout (new in the
[requirements](docs/admin/installation-docker.md#requirements)) and the rate
limit in your environment file (`MEDIA_RECORDING_RATE_LIMIT_AVERAGE=300`,
`MEDIA_RECORDING_RATE_LIMIT_BURST=100`).

### Fixed

- Surveys with more than roughly 80 recordings: the Recordings page showed
  `SERVICE_ERROR`, "Download all recordings as ZIP" failed and
  `mediarecording orphans` skipped the survey, because the plugin cut the
  upload service's list after 64 KB (GitHub issue #6).
- `mediarecording orphans --apply` deleted recordings of submitted responses
  after a survey had been deactivated and activated again: it looked for the
  archived responses under the table name of LimeSurvey 6 (`old_survey_*`)
  instead of `old_responses_*`. If this job ran on such a survey with 2.0.0
  to 2.2.0, check the recordings of its earlier runs; the upload service's
  log lists every deletion.
- Recording questions with LimeSurvey's "Encrypted" setting: the Recordings page
  showed no response IDs, replaced takes were not deleted, and
  `mediarecording orphans --apply` deleted the recordings of submitted
  responses, because the encrypted answers were not recognised. If the
  answers cannot be decrypted, the job now leaves the survey alone.
- The Recordings page, single downloads and the ZIP now name recordings by
  response ID also after the survey was deactivated, and after it was activated
  again (for example the pilot's recordings during the main study). Before,
  these files were called `no-response_...`.
- Conditions on a recording question, such as `!is_empty(VOICE)`, now react to
  saving and deleting on the same page. Before, the dependent question appeared
  only after a page change.
- Recorder: if a condition hides the question during a recording, the
  microphone and camera are switched off. Before, they kept running unseen.
- Recorder: after a reload in the middle of a recording, respondents can start
  again at once and read that the last recording was not saved. Before, they
  saw only **Discard**. A reload while replacing a recording keeps the saved
  one.
- After an update, browsers load the new recorder at once. Before, they kept
  the old one until `flushassets` had run, and could get half a script from a
  page opened during that moment. The update no longer needs `flushassets`.
- A download that ended early (service restarted, time limit) looked complete,
  so a ZIP could be broken without notice. The ZIP now announces its exact
  size, browsers report an incomplete download, and long downloads no longer
  end at PHP's time limit.
- Upload service: when several hundred respondents saved at the same moment,
  some uploads could be cut off and had to be saved again. They now wait for
  their turn, and a rush of uploads is through several times faster. The
  upload service image has to be rebuilt for this (part of every update).
- Recordings uploaded or deleted while the Recordings page or the orphan
  cleanup reads a long list no longer make it skip or repeat other recordings.
- Recorder: an upload without any answer now ends with an error and **Save**
  instead of waiting forever. Errors that saving again cannot solve (session
  expired, page out of date, too many recordings) say so and ask to reload.
- Recorder: a phone locked during a recording no longer reports a duration
  beyond the maximum, which the service refused. If the microphone or camera
  disappears, the take up to that moment is kept.
- Leaving the page with an unsaved recording now asks first.
- If the upload service hangs, respondents reach the end page after a few
  seconds instead of up to a minute, and administrators get an error instead
  of an endless wait.
- Upload service: a full disk for temporary files is reported as
  `INSUFFICIENT_STORAGE` and a media check that could not run as
  `MEDIA_CHECK_UNAVAILABLE`, instead of as an invalid recording. Such failures
  no longer use up the upload limit of the page. Temporary files of
  interrupted uploads are removed.

### Changed

- The rate limit in the examples is 300 uploads per minute and address with a
  burst of 100 (before 30 and 10): a lab or lecture hall usually shares one
  address.
- The installation guide asks for a longer read timeout in Traefik. Its
  default ends every upload after 60 seconds, which large videos on slow
  connections exceed.

### Added

- Tests against real LimeSurvey versions in CI, among them ten survey set-ups,
  the ways respondents take through a survey (conditions, "Resume later",
  second device, two tabs, reloads, screen-out), changed and deleted responses,
  500 simultaneous participants, a failing upload service, Traefik, the largest
  files and copied surveys.
- The guide for survey authors explains conditions on recordings and what to do
  before deleting a survey.

## 2.2.0 - 2026-12-16

### Added

- Question types **Audio recording** and **Video recording** (group
  "Recordings") in LimeSurvey's classic question editor, next to Short free
  text with "Record the answer", which stays the only way in the new editor.
  Both ways share all recording settings, the recorder and the Recordings
  page. The plugin installs the two question themes itself into LimeSurvey's
  user question theme directory (on activation and when the classic question
  editor opens; LimeSurvey's upload directory must be writable). The new
  editor shows such a question as not supported there (settings read-only);
  the survey runs. The survey authors' guide explains both ways with
  screenshots and all three ways to the Recordings page.

### Changed

- "Use as technical check" and "Screen-out URL" moved from their own
  settings section "Technical check" to the end of the section "Recording",
  in both editors; the technical check only applies to recording questions.
  Attribute names and saved values are unchanged.
- Touch-screen safety of the recorder buttons (GitHub issue #2): destructive
  actions (`Cancel`, `Discard`, `Delete`) are separate buttons with fixed
  labels in their own muted row below a divider; the forward actions keep
  fixed places, so a double tap, ghost click or fat-finger tap can no longer
  land on a destructive button that replaced the one just tapped. `Save` and
  `Retry` are one button (`Save`). A button that has just appeared ignores
  taps for 400 ms (keyboard use is not delayed). `Discard` and `Delete` ask in
  an in-page dialog with a briefly disabled confirm button and "Keep
  recording" focused instead of the browser's confirm box. Buttons are at
  least 44 px high, with 12 px gaps and no double-tap zoom or text
  selection. Notices now appear below the buttons.
- Finish no longer makes the recorder jump: the live camera and the recorded
  take share one box in the camera's shape (portrait on phones, at most half
  the screen height), the playback bar's row is reserved on video
  questions, and the microphone level row stays in place (invisible) after
  recording.
- iOS Safari: the live camera picture no longer shrinks inside its box when
  recording starts (Safari kept the old size after the stream changed size;
  the live element is now laid out again).
- Diagnostics: `mrqdebug=1` in the survey URL shows a panel with the video
  element sizes for checking layouts on real phones (see the testing guide);
  the panel is its own script, `media-recording-layout-debug.js`.
- A take larger than the upload limit no longer offers saving again.

## 2.1.0 - 2026-12-04

### Added

- The recorder announces every state change as a bubbling `mrq:state` DOM
  event (question ID and code, medium, state, previous state, recorded
  duration; no media, references or participant data), so other scripts on
  the survey page, such as an interaction logger, can record the recording
  timeline. See [Architecture](docs/developer/architecture.md#6-browser-modules).
- A task marked with class `mrq-prompt` in the question text stays hidden
  until the first recording starts, so respondents meet it while recording
  (see the guide for survey authors).
- Question setting **Min duration (seconds)**: a shorter take cannot be
  saved and respondents are asked to record a longer answer (checked in the
  browser).
- `scripts/test-integration.ps1` takes `-LimeSurveyImage` and `-Project` to
  run the integration tests against another LimeSurvey 7 image in a separate
  stack; it also passes the upload port to the tests, so `-Port` works.

### Tested

- LimeSurvey 7.13.0 (`martialblog/limesurvey:7.13.0-261130-apache`): the
  full integration test passes.

## 2.0.0 - 2026-12-02

Version 2.0.0 follows 1.2.0. It includes all changes made in the 1.3.0
release candidates; 1.3.0 itself was never released.

### Breaking changes (since 1.2.0)

- **LimeSurvey 7 only.** LimeSurvey 6 is no longer supported.
- **Configuration only through environment variables.** The plugin settings
  in LimeSurvey's interface are removed (endpoint, secret, grant lifetime,
  service URL and the other values). Set `MEDIA_RECORDING_*` variables for
  LimeSurvey's web server and for the orphan job; see the
  [Configuration Reference](docs/admin/configuration.md).
- **One kind of recording question:** a Short free text question with the
  setting **Record the answer** = audio or video. The question themes
  `Audio Recording` / `Video Recording` are removed; existing surveys must be
  converted (see migration).
- **Quality presets replace per-question capture settings.** Authors choose
  Standard or High; one operator duration cap
  (`MEDIA_RECORDING_MAX_DURATION_SECONDS`, default 300 s) applies to all
  presets, and the upload size limit follows from it. A question without a
  valid preset uses Standard. Audio Standard records at 48 kbit/s instead of
  128 kbit/s.
- **No respondent identity leaves LimeSurvey.** The `respondentid` question
  and the identity claims of the upload grant are removed; the upload service
  stores only an opaque response subject (an HMAC). Downloads and ZIP entries
  are named `<response ID>_<question code>.<ext>` (for example
  `123_VOICE.webm`), or `no-response_<question code>_<id>.<ext>` when no
  submitted response refers to the recording. Files are stored neutrally as
  `<survey>/<question>/<random id>.<ext>`.
- **File Browser removed** from the Compose examples and the documentation;
  researchers use the new Recordings page.
- **Admin routes stay internal:** the Traefik examples do not route
  `/mrq-upload/api/v1/admin`, and the upload service refuses admin requests
  that passed a proxy (`X-Forwarded-For`, `Forwarded`) unless
  `MEDIA_RECORDING_ADMIN_ALLOW_PROXIED=1`.
- **1.0/1.1 compatibility removed:** version-1 upload grants, the multipart
  upload token, issuing of `rec_s0_` references and the state migration
  command. Saved answers stay valid. Installations older than 1.2.0 update to
  1.2.0 first.

### Migration from 1.2.0 or a 1.3.0 release candidate

Convert surveys that use the old question themes, move the plugin settings
into environment variables, set up the orphan clean-up job, remove File
Browser and rebuild the upload-service image. A 1.3.0 release candidate also
needs its `convert` and `presets` commands run before the update and the
removed `MEDIA_RECORDING_AUDIO_MAX_BYTES` / `MEDIA_RECORDING_VIDEO_MAX_BYTES`
variables dropped. The exact steps and rollback are in
[Updating](docs/admin/upgrade.md).

### Added

- **Recordings page** in each survey (button on the Responses page, entry in
  the Tools menu), built like LimeSurvey's Responses page: filter by response
  ID and question, sortable columns, an action menu per row, selection with
  "Download selected as ZIP" and "Delete selected", 5/10/20/50/100/250/500
  rows per page (default 20). Access follows the survey permissions
  *Responses: read* (list, download, ZIP) and *Responses: delete* (delete);
  no shared credentials, no second login. ZIPs are streamed (ZIP64 when
  needed) and contain `recordings.csv` with response ID, recording details
  and deletion date.
- Upload-service admin routes for list, download, ZIP and delete, used server
  to server with 60-second admin grants scoped to one survey and one action,
  logged with the LimeSurvey user ID. A grant for a single recording
  (download, delete, discard replaced takes) also names that recording and
  covers no other. New setting `MEDIA_RECORDING_SERVICE_INTERNAL_URL`.
- `MEDIA_RECORDING_DISPLAY_TIMEZONE` (default `UTC`) sets the time zone of the
  times on the Recordings page; the column headers name it. `recordings.csv`
  keeps UTC in ISO 8601.
- **Retention notice:** the Recordings page, the help of "Record the answer"
  and the classic question editor show the retention period reported by the
  upload service, and the Recordings page shows each recording's deletion
  date (highlighted at seven days or fewer).
- **ffmpeg media check:** every upload is remuxed by stream copy (no
  re-encoding), metadata is dropped, the real duration is stored, and
  unreadable files, unexpected codecs and over-long recordings are refused.
  Debian's ffmpeg is pinned in the image (`FFMPEG_DEBIAN_VERSION`);
  `MEDIA_RECORDING_MEDIA_PROCESSING=0` switches the check off.
- **Disk protection:** below `MEDIA_RECORDING_MIN_FREE_GB` (default 5 GB) new
  participants of surveys with recording questions see a "temporarily
  unavailable" page while participants already inside finish; below
  `MEDIA_RECORDING_MIN_FREE_BYTES` uploads are refused. The Recordings page
  shows a banner and administrators are mailed once per incident.
- Console command `mediarecording orphans [--apply]`: deletes recordings that
  no submitted or resumable response refers to after
  `MEDIA_RECORDING_ORPHAN_HOURS` (default 48). Run it daily.
- Replaced takes are deleted when the response is submitted.
- Live microphone level meter, a hint after five seconds without sound and a
  warning when a finished take is silent.
- Technical-check questions: only a saved take of the minimum length with
  audible sound passes; after a proven technical failure respondents can end
  the study and are screened out to a configurable URL.
- Each recording stores the delivered device settings (resolution, frame
  rate, sample rate, channels, processing), shown on the Recordings page and
  in `recordings.csv`.
- Authors are warned when a question's quality and duration exceed the
  upload limit, and when a recorded question no longer records.
- Installation without Docker: guide and examples for Apache, nginx, php-fpm
  and systemd timers (`deploy/without-docker/`).
- Documentation by audience (`docs/user`, `docs/admin`, `docs/developer`)
  with a configuration reference, upgrade guide, security model, design
  decisions, a German guide for survey authors, `AGENTS.md` and
  `MAINTAINING.md`.

### Changed

- The upload-service image is built on PHP 8.5 (`php:8.5-apache`) instead of
  PHP 8.2 and disables `session.upload_progress`. The production Compose
  example pins an exact LimeSurvey 7 image, and the upload-service image is
  tagged with the release version.
- Translated, actionable upload errors with a visible error code; Retry is
  offered only when retrying can help.
- "Upload" is renamed to "Save" / "Speichern"; LimeSurvey's stale mandatory
  error is hidden after saving.
- The browser code finds its configuration through the question container
  (LimeSurvey 7 renders no question ID).
- Code split into small modules (browser scripts by concern, plugin services,
  upload-service units); browser tests grouped by topic.
- Local demo and development stacks moved to `dev/`, screenshots to
  `docs/images`.
- `RECORDINGS_RETENTION_DAYS` and `RECORDINGS_CLEANUP_INTERVAL_SECONDS` are
  renamed to `MEDIA_RECORDING_RETENTION_DAYS` and
  `MEDIA_RECORDING_CLEANUP_INTERVAL_SECONDS`; the old names are not read.
- The integration test, the demo and the development stacks use the same
  pinned LimeSurvey image as the production example
  (`martialblog/limesurvey:7.12.1-261125-apache`).
- Known limitations (devices not yet tested on real hardware, installation
  without Docker not run end to end, the new editor) are documented in the
  README and the [Compatibility Matrix](docs/admin/compatibility.md).

### Removed

- Plugin settings in LimeSurvey's interface (replaced by environment
  variables).
- The question themes `Audio Recording` / `Video Recording`.
- The `respondentid` identity, the Identity column and identity search.
- File Browser and its `RECORDINGS_BROWSER_*` variables.
- Version-1 upload grants, the multipart upload token, `rec_s0_` issuing,
  the state migration command and the `mrq_variant` theme setting.
- The combined test setup with the separate TokenJourney plugin.

### Fixed

- iOS Safari uploads: the upload service stores the container format it
  detects instead of rejecting a mismatch with the browser-declared MIME
  type, and logs the reason for every rejected file.
- German texts use proper umlauts.
- The switches **Allow re-recording** and **Technical check** declare their
  Yes/No options, so LimeSurvey's new editor shows their current value.
- The new-editor integration test waits until each choice is saved.

## 1.2.0 - 2026-09-21

- Require explicit Upload for all recordings; remove the automatic-upload option.
- Add device preparation and a countdown before audio/video recording starts.
- Unify status, duration and consistently sized recording/review buttons.
- Add Preview, Discard, Upload, Replace and confirmed server-side Delete flows.
- Couple native mandatory validation to the saved upload reference.
- Fix delayed preview and replay in Chrome/Edge; preserve paused playback position.
- Recover from preview errors and ignore stale asynchronous playback results.
- Release device resources/listeners on teardown without clearing saved answers.
- Separate translations, remove unused status state and duplicate button tables,
  and document architecture, deletion semantics and maintenance workflows.
- Verify local LS6/LS7 flows and desktop browser regressions. Native Safari/iOS
  recording and playback remain unverified and are deferred to a later device check.
- Added tested LimeSurvey 7 compatibility while retaining LimeSurvey 6 compatibility.
- Resolve native answer names through `Question::getBasicFieldName()` and isolate
  the version-dependent response session key in one helper.
- Refresh trusted identity after the previous page POST and validate LS7 native
  recording fields against the active survey session.
- Allow Previous navigation from an empty mandatory recorder; retain forward validation.
- Match rendered question ownership exactly and skip expected off-page bootstrap
  entries, preventing partial-ID and LS7 native-name/question-code collisions.
- Add isolated LS7/LS6 Docker stacks and repeatable real-browser integration tests.

## Earlier 1.1 development (included in 1.2.0; not separately released)

### Added

- Server-validated, response-bound recording references and versioned upload
  grants.
- Stable fallback identities when no `respondentid` is available.
- Private state storage, atomic idempotency handling, media-container checks,
  readiness checks, and automatic retention cleanup.
- A state-migration command, validated versioned release bundle, checksums, focused PHP
  tests, and continuous integration.

### Changed

- Respondent identity now comes only from trusted LimeSurvey state. Browser and
  query-string identity fields are ignored.
- Media files and internal metadata use separate storage roots; File Browser
  (removed in 2.0.0) exposed media only.
- Re-recording commits a new file and retains the previous file until its
  ordinary upload-time retention deadline, avoiding data loss if LimeSurvey's
  subsequent answer save is interrupted.
- Reference deployments pin LimeSurvey 6.17.4 and File Browser 2.63.18 and
  require explicit secrets, origins, passwords, and retention.

### Compatibility

- Existing LimeSurvey answer values are not rewritten.
- Existing unsigned references remain valid when they are the trusted saved
  answer.
- Version 1 upload grants remain accepted during the 1.1 compatibility period.

## 1.0.0

- Initial public audio/video question plugin, themes, browser recorder, PHP
  upload service, and Docker deployment examples.
