# Testing

Install Node.js 22, PowerShell 7 and Docker with Compose. PHP is not needed on
the host; PHP tests run in containers.

```powershell
npm ci
npx playwright install chromium
```

## Quick Checks

```powershell
pwsh ./scripts/test.ps1
```

This runs, without a LimeSurvey instance:

- PHP syntax of all sources (`scripts/check-php.php`);
- PHP code style, PSR-12 with `array()` (PHP-CS-Fixer in its official
  container, configured in `.php-cs-fixer.dist.php`; the command to apply it
  is in that file);
- JavaScript syntax, ESLint (`eslint.config.js`, correctness rules only),
  Markdown links, version consistency, translations and the error codes and
  page sizes in `openapi.yaml` (`npm run check:js`, `lint:js`, `check:docs`,
  `check:version`, `check:translations`, `check:api`);
- the Playwright browser suite (`tests/browser/`), which drives the real
  controller with a fake `MediaRecorder` and a mocked upload endpoint;
- plugin unit tests (`tests/php/run.php`); and
- upload-service tests (`upload-service/php/tests/run.php`).

Pass `-DockerContext <name>` if Docker's current context is not the right one.

The browser suite is organised by topic (binding, recording, recovery,
replace/delete, sound, navigation, technical check, upload errors,
interruptions).
`tests/browser/support/recorder-fixture.js` loads the plugin scripts in the
order listed in `AssetRegistry::FRONTEND_SCRIPTS`, so a new script file only
needs to be registered there.

## Integration Tests

```powershell
pwsh ./scripts/test-integration.ps1
pwsh ./scripts/test-integration.ps1 -Fresh -UsePackages
```

The runner starts a disposable stack (`mrq-quality-ls7`) with MariaDB, the
LimeSurvey image the production example pins (`7.12.1-261125-apache`) and the
upload service, installs the plugin, seeds a fixture survey and walks it in a
browser: response subject,
audio and video upload, signed references, previous/next/reload persistence
and the metadata audit. It then creates the users `researcher` (responses read
on the fixture survey) and `outsider` (no permission) and checks the
Recordings page (`tests/integration/recordings-page.cjs`): entry points,
response IDs, deletion dates, single and ZIP downloads (verified with
LimeSurvey's own ZipArchive), 403 for the outsider, no delete for the reader,
deletion by the administrator and no admin grant in pages or logs. Then it
creates recording questions in the new and in the classic editor, checks the
disk pause and the orphan cleanup, and re-recorded answers. Finally it covers
what happens in larger or longer studies: many recordings, all survey formats,
the ways through a survey, changed and deleted responses, a crowd of
participants, a failing upload service, Traefik, the largest files and copied
surveys (see the table below).

CI runs the whole test on LimeSurvey 7.12.1 and 7.14.0 with every pull request.
Every bug found in use gets a test here, in the browser suite or in the unit
tests that fails without its fix.

- Ports: 8187 (survey) and 8188 (upload); `-Port` chooses the survey port,
  upload uses the next one.
- `-Fresh` resets only the quality project after checking its name and
  volumes. Other stacks are never touched.
- `-LimeSurveyImage` and `-Project` test another LimeSurvey 7 image in a
  stack of its own, for example before a new release becomes the pin:
  `pwsh ./scripts/test-integration.ps1 -Fresh -Port 8197 -Project mrq-ls713 -LimeSurveyImage martialblog/limesurvey:7.13.0-261130-apache`.
- `-UsePackages` builds the release ZIPs, mounts the plugin and builds the
  upload service from their extracted contents instead of the source tree,
  which proves the packages are complete.
- The generated Compose file, `LS7-runtime.json` and further evidence are
  written to `test-results/`.
- Stop a stack with
  `docker compose -f test-results/mrq-quality-ls7.compose.json stop`.

The LimeSurvey image tag is set at the top of the runner (`$limesurveyImage`).
The runner uses the same exact image tag as the production example, so the
tests show what is deployed; `test-results/LS7-runtime.json` records the
tested version. To check a newer LimeSurvey release, change the tag as
described in [MAINTAINING.md](../../MAINTAINING.md#after-a-limesurvey-update).

Files in `tests/integration/`:

| File | Purpose |
| --- | --- |
| `support.cjs` | shared set-up: stack address, `docker compose`, fixture and plugin console commands, admin login |
| `TestFixtureCommand.php` | LimeSurvey console command `testfixture`: surveys, users, plugin installation, evidence |
| `recording-walk.cjs` | admin login, baseline survey, recording walk (`admin`, `baseline`, `recording` modes) |
| `audit-recording.cjs` | stored response, metadata and media hashes after the walk |
| `recordings-page.cjs` | Recordings page, downloads, permissions, deletion |
| `new-editor.cjs` | a recording question created and answered in LimeSurvey's new editor |
| `classic-editor.cjs` | a recording question created in the classic editor |
| `question-types.cjs` | the question types Audio/Video recording: installed by the plugin, listed with their preview in the classic type selector, chosen, recorded and listed on the Recordings page; the new editor shows them read-only and its settings still load |
| `storage-pause.cjs` | disk pause for new participants but not for those who come back to an unfinished response, incident mails, `orphans` command |
| `replaced-takes.cjs` | re-recorded answers and the retention notice |
| `respondent.cjs` | a participant without a browser (HTTP only), for the tests with many participants |
| `respondent-paths.cjs` | a browser goes the ways respondents take: conditions on a recording, "Resume later", an access code on a second device, leaving while recording, two tabs, several recorders on a page, previews, the technical check with both kinds of screen-out, a task shown only while recording, every survey theme at phone width |
| `response-changes.cjs` | what happens to recordings when responses change: a second activation, imported responses with the same IDs, a deleted response, a full quota, "Exit and clear survey", a deleted survey |
| `survey-runs.cjs` | 600 recordings in one survey, then deactivation and the next activation |
| `survey-variants.cjs` | ten survey set-ups (question by question, all in one, encrypted answers, access codes, anonymised, two languages, ...): references, response IDs, ZIP names, and the orphan cleanup before and after a new activation |
| `crowd.cjs` | 100, then 500 participants with eight videos each at the same time; `MRQ_TEST_PARTICIPANTS=50,1000` changes the rounds; then 800 uploads at the same moment |
| `faults.cjs` | the upload service hangs, stops and restarts while a study runs |
| `behind-traefik.cjs` | a real Traefik with the labels and the read timeout of the Docker example: 80 uploads from one address, a 75-second upload, blocked admin routes |
| `largest-files.cjs` | the longest recording of every preset through upload, download and ZIP, compared by hash |
| `copied-survey.cjs` | a copied and an imported survey keep the recording settings and record |

`tests/support/LimeSurveyFixtures.php` holds the steps the integration
fixtures share with the Recordings page demo (`dev/recordings-demo`).

## API Tests

With a running upload service:

```bash
MRQ_API_URL=http://127.0.0.1:8081 \
MRQ_TEST_ALLOWED_ORIGIN=http://localhost:8080 \
MRQ_TEST_SIGNING_SECRET=<secret of that service> \
npm run test:api
```

## Device Matrix

Playwright device emulation (phones, tablets, desktop) catches layout and
control-flow problems on small screens. It does not exercise real codecs or
permission prompts: Windows WebKit is not Safari. Every release that changes
recording or upload behaviour needs a real-device check on an iPhone (Safari),
an Android phone (Chrome) and a desktop browser, using the checklist in the
[User Guide](../user/survey-authors.md#before-launching-a-study).

For real playback in other engines, install them and set
`MRQ_CROSS_BROWSER=1`. The real-playback tests use the short Chrome
fake-device recordings in `tests/fixtures/media` (no participant data);
`MRQ_PREVIEW_FIXTURES` may point to another directory with `audio.webm` and
`video.webm`. Keep participant media out of the repository.

### Layout panel on a real phone

Open a survey with `mrqdebug=1` in the URL (for example
`index.php/123456?newtest=Y&mrqdebug=1`) to show a panel at the bottom of the
page with the recorder state and, for the live and recorded video elements,
their rendered size, stream and track size and computed sizing styles,
refreshed every 500 ms. The setting stays on for the browser tab, because
LimeSurvey's next pages drop the URL parameter; `mrqdebug=0` switches it off.
The panel only reads sizes and sends nothing. It is the script
`media-recording-layout-debug.js`, independent of the recorder modules.

It found the iOS Safari issue described in the
[architecture notes](architecture.md#6-browser-modules): when recording starts
the camera stream changes size and Safari keeps drawing the live picture at
the old size until the element is laid out again.

## Local Stacks

The demo and development stacks (Recordings demo with 62 seeded recordings,
full demo, plugin development) and their start and stop commands are
described in [dev/README.md](../../dev/README.md).

## Release Packaging

```powershell
pwsh ./scripts/package-release.ps1
```

builds two ZIPs and `SHA256SUMS` in `dist/` and validates their contents:

- `MediaRecordingQuestion-<version>.zip`: every file tracked under
  `plugin/MediaRecordingQuestion/` (the script uses `git ls-files`, so it
  needs `git`) plus `LICENSE`;
- `media-recording-deployment-<version>.zip`: the upload service, the
  `deploy/` examples, `dev/demo`, the documentation and the top-level
  Markdown files; the script refuses `.env` files, runtime data, media and
  key files.

`npm run check:version` fails when `VERSION`,
`plugin/MediaRecordingQuestion/config.xml`, `upload-service/openapi.yaml` and
the upload-service image tag in the Compose files disagree. The release steps
are in [MAINTAINING.md](../../MAINTAINING.md).
