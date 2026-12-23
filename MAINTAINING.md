# Maintaining

How to release a new version, keep the pinned dependencies current and check
the plugin after a LimeSurvey update. Contributors start with
[CONTRIBUTING.md](CONTRIBUTING.md); this page is for the people who merge and
release.

## Supported Versions

Only the newest release line receives fixes (currently 2.2.x, see
[SECURITY.md](SECURITY.md)). Which LimeSurvey, PHP, database and browser
versions are tested is listed in
[Compatibility](docs/admin/compatibility.md); update that page whenever a
pin below changes.

## Versioning

The project follows [Semantic Versioning](https://semver.org/). Plugin,
upload service and deployment examples share one version:

- **patch** (2.0.1): fixes without changed configuration, storage format or
  API;
- **minor** (2.1.0): new features that existing installations can take
  without manual steps;
- **major** (3.0.0): anything that needs a manual step: removed or renamed
  environment variables, changed upload or admin API, a new minimum
  LimeSurvey or PHP version, or a storage change. Saved answers
  (`rec_s1_...`) must stay valid in every release.

## Cutting A Release

1. **Set the version** in every file that carries it.
   `npm run check:version` (`scripts/check-version.js`) fails until all
   agree:
   - `VERSION`;
   - `plugin/MediaRecordingQuestion/config.xml` and the `config.xml` of both
     question themes in `plugin/MediaRecordingQuestion/question-themes/`
     (`<version>`);
   - `upload-service/openapi.yaml` (`info.version`);
   - the upload-service image tag `limesurvey-media-recording-upload:<version>`
     in `deploy/ubuntu-traefik-limesurvey/docker-compose.media-recording.yaml`,
     `deploy/ubuntu-traefik-limesurvey/docker-compose.limesurvey-with-media-recording.yaml`
     and `dev/demo/docker-compose.yml` (every occurrence in each file).
2. **Update [CHANGELOG.md](CHANGELOG.md)**: a section `## X.Y.Z - YYYY-MM-DD`
   at the top with the user-visible changes; for a major release also
   "Breaking changes" and a short migration note. Put the detailed steps in
   [Updating](docs/admin/upgrade.md).
3. **Run the checks** (needs Node.js 22, PowerShell 7 and Docker):

   ```powershell
   npm ci
   npx playwright install chromium
   pwsh ./scripts/test.ps1
   pwsh ./scripts/test-integration.ps1 -Fresh -UsePackages
   ```

   `-UsePackages` builds the release ZIPs and runs the integration tests
   against their extracted contents. Changes to recording or upload behaviour
   also need the real-device check in
   [Testing](docs/developer/testing.md#device-matrix).
4. **Build the archives** locally and look at them:

   ```powershell
   pwsh ./scripts/package-release.ps1
   ```

   The script needs `git` (it packs the tracked files of the plugin, the
   upload service, `deploy/`, `dev/demo/` and `docs/`), writes
   `dist/MediaRecordingQuestion-<version>.zip`,
   `dist/media-recording-deployment-<version>.zip` and `dist/SHA256SUMS`, and
   fails when a required file is missing or a secret or runtime file would be
   packed. Do not commit `dist/`.
5. **Merge** the release commit to `main` through a pull request with green
   CI.
6. **Tag** the merge commit and push the tag:

   ```bash
   git tag -a vX.Y.Z -m "X.Y.Z"
   git push origin vX.Y.Z
   ```

7. **CI publishes the release.** On a `v*` tag `.github/workflows/ci.yml` runs all
   checks, builds the archives (`checks`) and tests against real LimeSurvey
   versions (`integration`); `verify` is green when both are. The `release` job
   then checks that the tag equals `v` + `VERSION`, downloads exactly the
   archives `checks` built and creates the GitHub release with
   them. If the tag and `VERSION` disagree, nothing is published: delete the
   tag, fix it and tag again.
8. Check the release page (two ZIPs and `SHA256SUMS`) and announce breaking
   changes to the administrators of known installations.

## Pinned Dependencies

Pins are bumped on purpose, one at a time, each in its own pull request with
green CI. After every bump run `pwsh ./scripts/test.ps1`; for runtime images
also `pwsh ./scripts/test-integration.ps1 -Fresh`.

| What | Where it is set | Notes |
| --- | --- | --- |
| PHP base image of the upload service | `upload-service/php/Dockerfile`, first line (`FROM php:8.5-apache`) | `scripts/test.ps1` reads the image from the first line; keep `FROM` there. Also update [Compatibility](docs/admin/compatibility.md). |
| ffmpeg | `ARG FFMPEG_DEBIAN_VERSION` in `upload-service/php/Dockerfile` | See below. |
| Oldest PHP for the plugin | `php:8.2-cli` in the "Lint and test PHP" step of `.github/workflows/ci.yml` | Raise only together with the documented minimum PHP version. |
| LimeSurvey (production example) | `martialblog/limesurvey:<version>-apache` in `deploy/ubuntu-traefik-limesurvey/docker-compose.limesurvey-with-media-recording.yaml` | Exact tag. See [After A LimeSurvey Update](#after-a-limesurvey-update). |
| LimeSurvey (tests and dev stacks) | `$limesurveyImage` near the top of `scripts/test-integration.ps1`; `dev/demo/docker-compose.yml` (`LIMESURVEY_IMAGE`), `dev/plugin-dev/docker-compose.yml`, `dev/recordings-demo/docker-compose.yml` | The same exact tag as the production example; move all of them together (see [After A LimeSurvey Update](#after-a-limesurvey-update)). |
| LimeSurvey (CI) | `matrix.limesurvey` of the `integration` job in `.github/workflows/ci.yml` | The production tag and the newest release that passed. |
| MariaDB | `mariadb:10.11` in the deployment example, the dev stacks and `scripts/test-integration.ps1` | Follow the LimeSurvey image's supported databases. |
| busybox (volume permission init) | `busybox:1.37` in both `deploy/ubuntu-traefik-limesurvey/*.yaml` files and `dev/demo/docker-compose.yml` | Used only for `mkdir`, `chown`, `chmod`. |
| Node packages (Playwright, ESLint) | `package.json`, `package-lock.json` | `npm outdated`, then `npm install --save-dev <package>@<version>`; after a Playwright update also `npx playwright install chromium`. |
| Node.js | `node-version` in `.github/workflows/ci.yml` | |
| CI runner | `runs-on: ubuntu-24.04` in `.github/workflows/ci.yml` | Pinned because Playwright 1.59 cannot install Chromium on newer Ubuntu images; move it together with a Playwright update. |
| GitHub Actions | `actions/checkout`, `actions/setup-node`, `actions/upload-artifact`, `actions/download-artifact` in `.github/workflows/ci.yml` | `upload-artifact` and `download-artifact` must stay on the same major version. |
| OpenAPI validator | `openapitools/openapi-generator-cli:v7.14.0` in `.github/workflows/ci.yml` | |
| PHP-CS-Fixer | `ghcr.io/php-cs-fixer/php-cs-fixer:3-php8.4` in `scripts/test.ps1`, `.github/workflows/ci.yml` and the comment in `.php-cs-fixer.dist.php` | Change all three together; a new fixer version may require `fix` once. |

### ffmpeg

The upload-service image installs Debian's `ffmpeg` package at an exact
version. When Debian publishes a security update, the old version leaves the
mirror and `docker build` fails on purpose. Find the current version on the
same base image and raise the pin:

```bash
docker run --rm php:8.5-apache sh -c "apt-get update -qq && apt-cache policy ffmpeg"
```

Set `ARG FFMPEG_DEBIAN_VERSION` to the "Candidate" value, rebuild and run
`pwsh ./scripts/test.ps1` (the upload-service tests run against the real
ffmpeg in the built image). A new PHP base image may change the Debian
release and with it the ffmpeg version; bump both together.

## Translations

Admin texts (Recordings page, question settings, mails) use gettext:

1. Add or change the German entry in
   `plugin/MediaRecordingQuestion/locale/de/de.po`.
2. Run `node scripts/build-plugin-translations.js`. It compiles `de.po` to
   `locale/de/de.mo` and writes `locale/de-informal/de-informal.mo` from the
   same entries, with the formal sentences replaced by the informal ones
   listed in the `informal` map at the top of the script. Add an entry there
   when a new German text addresses the reader.
3. Commit the `.po` and both `.mo` files. `npm run check:translations` (part
   of `scripts/test.ps1` and CI) fails when the `.mo` files are out of date.

Respondent texts (the recorder in the survey) are not gettext: they live in
`plugin/MediaRecordingQuestion/assets/src/js/media-recording-i18n.js`.

## After A LimeSurvey Update

The plugin uses LimeSurvey events, the survey session and the admin pages, so
a new LimeSurvey release can break it without a code change here. Before
raising the production pin:

1. Set the new exact tag in `$limesurveyImage` in
   `scripts/test-integration.ps1` and run
   `pwsh ./scripts/test-integration.ps1 -Fresh -UsePackages`;
   `test-results/LS7-runtime.json` records the version that was tested.
2. When it passes, put the tag into the `integration` matrix of
   `.github/workflows/ci.yml`, so that every change is tested with it, and
   move the same tag in the dev stacks (table above).
3. Check by hand in a dev stack (see [dev/README.md](dev/README.md)) what the
   integration tests do not cover:
   - creating and editing a recording question in the new and the classic
     editor ("Record the answer" visible, settings saved);
   - recording, saving, replacing and deleting in a survey on a phone and a
     desktop browser;
   - "Resume later", Previous/Next and page reload keep the saved answer;
   - the Recordings page: entry on the Responses page and in the Tools menu,
     filters, page sizes, single and ZIP download, delete, permissions of a
     user with only *Responses: read*;
   - the disk pause page and the incident mail;
   - `mediarecording orphans` (list without `--apply`).
4. Known coupling points: the survey session key
   (`LimeSurvey\Models\Services\SurveySessionState`, `responses_<sid>`), the
   question attribute captions in the new editor, and the Responses page
   layout the Recordings page imitates. See [AGENTS.md](AGENTS.md#pitfalls).
5. Raise the tag in
   `deploy/ubuntu-traefik-limesurvey/docker-compose.limesurvey-with-media-recording.yaml`,
   update [Compatibility](docs/admin/compatibility.md) and add a changelog
   line.
