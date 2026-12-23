# Notes For AI Coding Agents

This file orients automated coding agents. Humans should start with the
[README](README.md) and [docs/README.md](docs/README.md); everything here is
also true for them.

## What The System Is

- `plugin/MediaRecordingQuestion/`: a LimeSurvey 7 plugin (PHP 8.2+, no
  Composer) plus plain browser JavaScript and CSS under `assets/src/`. No
  build step: the files in `assets/src` are served as they are.
- `upload-service/php/`: a framework-free PHP 8 service (namespace
  `MediaRecordingUpload\`, own autoloader in `src/autoload.php`) that stores
  recordings on the filesystem and runs ffmpeg on every upload.
- Plugin and upload service are deployed separately and share only a signing
  secret and a few rules (grant format, reference format, recording limits).
  Read [Architecture](docs/developer/architecture.md) before changing either.

## Hard Rules

- Never patch LimeSurvey core files. Use plugin events, plugin attributes and
  the plugin helper routes.
- Never commit secrets, `.env` files with real values, recordings or
  participant data. The media files in `tests/fixtures/media` are synthetic.
- Keep saved answers (`rec_s1_...`) valid across changes.
- Admin routes of the upload service (`/api/v1/admin/...`) must stay
  unreachable through the public proxy.
- Write code for readability first; comment *why* and LimeSurvey or security
  constraints, in English.
- Every source file (`*.php`, `*.js`, `*.cjs`, `*.css`, `*.ps1`) carries an
  `SPDX-License-Identifier: GPL-3.0-only` comment at the top; add it to new
  files.
- Configuration comes only from `MEDIA_RECORDING_*` environment variables;
  do not add plugin settings in LimeSurvey's interface.

## Commands

```powershell
npm ci
npx playwright install chromium
pwsh ./scripts/test.ps1                       # syntax, code style, lint, docs, translations, browser, PHP and service tests
pwsh ./scripts/test-integration.ps1 -Fresh    # real LimeSurvey 7 stack on ports 8187/8188
node scripts/build-plugin-translations.js     # after editing locale/de/de.po
pwsh ./scripts/package-release.ps1            # release ZIPs in dist/ (needs git)
```

`scripts/test.ps1` must pass before a pull request, and the integration
tests too when LimeSurvey behaviour is touched; CI
(`.github/workflows/ci.yml`) runs the same checks and must be green before a
merge. Code style is PHP-CS-Fixer for PHP and ESLint for JavaScript. Releases
and dependency pins: [MAINTAINING.md](MAINTAINING.md).

PHP is not needed on the host; PHP tests run in Docker containers. The
integration script creates and removes its own disposable stack only.

## Where Things Live

| Concern | Files |
| --- | --- |
| LimeSurvey hooks and wiring | `plugin/.../MediaRecordingQuestion.php` |
| Which questions record ("Record the answer" on Short free text, classic question types "Audio/Video recording") | `services/QuestionContextResolver.php`, `helpers/QuestionVariant.php`, `helpers/RecordingAttributes.php`, `question-themes/`, `services/QuestionThemeInstaller.php`, classic editor `assets/src/js/media-recording-admin.js` |
| Upload grants and signed references | `services/SignedUploadGrant.php`, `services/SignedFileReference.php`; service `src/Security/` |
| Quality presets and limits | plugin `helpers/QualityPresets.php`, service `src/Service/RecordingLimits.php` (must stay equal) |
| Recordings page | `services/RecordingsController.php`, `RecordingsQuery.php`, `RecordingsPage.php`, `RecordingsClient.php` (+ `CurlTransport.php`), `StoredAnswers.php` (reads encrypted answers), `ResponseArchives.php` (earlier activations), `assets/src/js/media-recording-recordings-page.js`; service `src/Admin/AdminApi.php` |
| Disk pause and orphan cleanup | `services/StorageGuard.php`, `StorageIncidentMail.php`, `ParticipantAdmission.php`, `OrphanCleanup.php`, `OrphanReferences.php`, `StoredAnswers.php`, `ResponseArchives.php`; service `src/Service/StorageStatus.php` |
| Media check | service `src/Service/MediaProcessor.php` |
| Recorder in the browser | `assets/src/js/media-recording-*.js` (load order in `services/AssetRegistry.php`; published by `services/AssetPublisher.php`) |
| Touch safety of the buttons (fixed cells, arming, in-page confirmation) | `assets/src/js/media-recording-touch-safety.js`, `media-recording-state-rules.js` (which action goes where), `views/recorder-shell.html`; tests `tests/browser/touch-safety.spec.js` |
| Layout panel for phones (`?mrqdebug=1`) | `assets/src/js/media-recording-layout-debug.js`; see `docs/developer/testing.md` |
| Console command | `commands/MediaRecordingCommand.php` (`orphans`); the work is in `services/OrphanCleanup.php`, `OrphanReferences.php` |
| Service configuration and limits | service `src/Config.php`, `src/Readiness.php`, `src/Service/UploadSizeLimits.php` |
| Admin texts (gettext) | `locale/de/de.po`; informal German overrides in `scripts/build-plugin-translations.js` |
| Respondent texts | `assets/src/js/media-recording-i18n.js` |

## Pitfalls

- A PHP syntax error in the plugin makes LimeSurvey mark the plugin as
  failed (`load_error` in the `plugins` table); it stays disabled after the
  fix until that flag is cleared. Lint before reloading a page.
- Plugin classes are not autoloaded: every new file must be required in
  `MediaRecordingQuestion.php` (and in the console command where needed).
  Class names use the prefix `MediaRecordingQuestion_`.
- New respondent-facing scripts must be added to
  `AssetRegistry::FRONTEND_SCRIPTS`; the browser tests read that list. The
  controller in `media-recording-question.js` is extended by `-status-view`,
  `-capture`, `-review`, `-answer` and `-page-events`, which must load after
  it.
- Upload-service classes are autoloaded but need `use` lines; the service
  test "every class name used in the sources resolves" catches a missing one.
- Every admin text needs a German entry in `locale/de/de.po`, then
  `node scripts/build-plugin-translations.js`; `npm run check:translations`
  fails otherwise.
- LimeSurvey 7.12 keeps the survey session under
  `LimeSurvey\Models\Services\SurveySessionState` (`responses_<sid>`).
- The new editor shows attribute captions but not help texts.
- Recording questions come in two forms that must behave the same: the
  question types `mediarecording_audio` / `mediarecording_video` (themes in
  `question-themes/`, classic editor only) and Short free text with
  `mrq_recording` (both editors). Keep recording logic out of the themes:
  they only fix the media; settings are the plugin attributes, rendering is
  `beforeQuestionRender`, the variant comes from `QuestionContextResolver`.
  The two theme folders must stay identical apart from `config.xml` and
  `assets/preview.png` (tested), and a theme without any attribute breaks
  LimeSurvey 7.13's new-editor settings for every question.
- The plugin copies the themes into `upload/themes/question/` only when
  their files change (fingerprint); after editing a theme, open the classic
  question editor once to install it.
- Configuration is read from environment variables
  ([Configuration Reference](docs/admin/configuration.md)); values marked
  "both" must be identical in LimeSurvey and the upload service.
- PHP style is checked, not just advised: apply it with the PHP-CS-Fixer
  command at the top of `.php-cs-fixer.dist.php` before committing.
- Integration tests change data in their stack; re-running one test alone on
  a used stack can fail where a fresh run passes.
