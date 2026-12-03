# Contributing

Contributions that keep the project small, readable and practical for
LimeSurvey research deployments are welcome. Report security problems
privately as described in [SECURITY.md](SECURITY.md), not in an issue.

## Development Setup

1. Install Node.js 22, PowerShell 7 and Docker with Compose. PHP is not
   needed on the host; PHP checks run in containers.
2. Run `npm ci` and `npx playwright install chromium`.
3. Run `pwsh ./scripts/test.ps1`.
4. For changes that touch LimeSurvey, run
   `pwsh ./scripts/test-integration.ps1 -Fresh` (see
   [Testing](docs/developer/testing.md)).

Use a stack from [dev/](dev/README.md) for changes that depend on LimeSurvey,
camera or microphone permissions, upload limits, storage or the Recordings
page.

## Code Style

- Read the [Architecture](docs/developer/architecture.md) for responsibility
  boundaries and where to change what, and [AGENTS.md](AGENTS.md) for
  conventions and pitfalls.
- Keep the runtime framework-free PHP (8.2 and newer) and plain browser
  JavaScript without a build step.
- **PHP:** PSR-12 with the long `array()` syntax, checked by PHP-CS-Fixer
  (`.php-cs-fixer.dist.php`; the command that applies it is at the top of
  that file).
- **JavaScript:** checked by ESLint (`eslint.config.js`, `npm run lint:js`);
  otherwise keep the style of the surrounding file.
- Every source file (`*.php`, `*.js`, `*.cjs`, `*.css`, `*.ps1`) starts with
  a comment line `SPDX-License-Identifier: GPL-3.0-only` (in PHP files right
  after `<?php`); new files too.
- Prefer small, explicit services over frameworks or abstraction layers; keep
  functions short and files focused.
- Comment LimeSurvey lifecycle constraints and security invariants, not
  obvious statements. Write code, comments and documentation in English.
- Upload-service log lines go through `MediaRecordingUpload\Log::event()`:
  codes, IDs and counts only, never grants, identities or file names.
- Preserve compatibility with saved `rec_s1_...` answers.
- Never commit secrets, recordings, participant data, runtime databases or
  test reports.

## Tests

- Add a regression test before fixing a reported behaviour.
- `pwsh ./scripts/test.ps1` runs PHP syntax, PHP-CS-Fixer, JavaScript syntax,
  ESLint, Markdown links, version and translation checks, the Playwright
  browser suite and the PHP tests of plugin and upload service.
- `pwsh ./scripts/test-integration.ps1 -Fresh` runs the plugin in a real
  LimeSurvey 7 stack.
- Admin texts need a German entry in
  `plugin/MediaRecordingQuestion/locale/de/de.po`; then run
  `node scripts/build-plugin-translations.js` (see
  [MAINTAINING.md](MAINTAINING.md#translations)).

## Pull Requests

1. Branch from `main` and keep one topic per pull request.
2. Update the documentation and add a line to the top section of
   [CHANGELOG.md](CHANGELOG.md) for user-visible changes.
3. Run `pwsh ./scripts/test.ps1` (and the integration tests where relevant)
   before pushing; do not commit `dist/`.
4. Open the pull request. CI (`.github/workflows/ci.yml`) runs the same
   checks plus the upload-service HTTP tests, the Compose and OpenAPI
   validation and the release packaging. A pull request is merged only with
   green CI and a maintainer's review.
5. Describe manual LimeSurvey or real-device checks that CI cannot run.

Releases are cut by maintainers; see [MAINTAINING.md](MAINTAINING.md).

By contributing, you agree that your contribution is provided under the
project's GPL-3.0-only licence.
