# Compatibility Matrix

Versions for release 2.2.2. "CI" means the GitHub Actions workflow
(`.github/workflows/ci.yml`) runs on every change; "integration test" means
`scripts/test-integration.ps1`, which runs against a real LimeSurvey stack
(see [Testing](../developer/testing.md#integration-tests)).

## Server Side

| Component | Supported | Tested |
| --- | --- | --- |
| LimeSurvey Community Edition | 7.x | 7.12.1 and 7.14.0: integration test in CI (`martialblog/limesurvey:7.12.1-261125-apache`, also used by the production example and the dev stacks, and `7.14.0-261208-apache`). 7.13.0 and 7.9.1: integration test run once by hand (`7.13.0-261130-apache` with version 2.2.0; `7.9.1-261102-apache` with version 2.2.1, without the media check and the new editor, see [LimeSurvey Editors](#limesurvey-editors)). |
| PHP for the plugin (LimeSurvey's PHP) | 8.2 or newer, with `curl` | unit tests in CI on PHP 8.2 and 8.5; integration test on PHP 8.4 (LimeSurvey image) |
| PHP for the upload service, Docker | 8.5 (`php:8.5-apache`, Debian 13) | CI: unit tests, HTTP API tests and image build |
| PHP for the upload service, without Docker | 8.2 or newer | not tested in CI |
| ffmpeg / ffprobe | the version in the image: Debian package `7:7.1.5-0+deb13u1` (ffmpeg 7.1) | CI, with the image; other versions are not tested |
| Database | whatever LimeSurvey supports; the plugin uses no tables of its own | MariaDB 10.11 |
| Docker | Docker Engine with the Compose plugin (`docker compose`) | the Compose examples are validated with `docker compose config` in CI (GitHub `ubuntu-24.04` runner) |
| Reverse proxy | Traefik (Docker examples); Apache 2.4 or nginx (examples without Docker) | the integration tests upload through Traefik 3.7 with the labels of the Docker example; the examples without Docker are not tested in CI |

LimeSurvey 6 is not supported by 2.x. The last release for LimeSurvey 6 was
1.2.0; the 1.x releases are not published in this repository. Other
LimeSurvey 7 releases are listed here only after the integration tests pass on
them; how to move to a newer LimeSurvey is described in
[Updating](upgrade.md#updating-limesurvey).

Without Docker, run the upload service's own tests with the server's PHP
before going live (no database or network needed):

```bash
cd /opt/limesurvey_recording_plugin/upload-service/php && php tests/run.php
```

## LimeSurvey Editors

Short free text questions with **Record the answer** are edited fully in
the new survey editor (default in LimeSurvey 7.12) and in the classic
editor. The question types **Audio recording** / **Video recording** (question
themes the plugin installs) exist only in the classic editor; the new editor
shows such a question read-only as "not supported", and the survey runs.
The integration tests cover all three. See
[Operations](operations.md#recording-questions).

The new editor has three limits that come from LimeSurvey, not from the plugin:

- In LimeSurvey 7.9.1 it does not show the settings of plugins at all, so
  recording questions can only be set up in the classic editor there. 7.12.1
  and newer show them.
- It shows the settings' captions but not their help texts. The retention
  period is therefore part of the caption of **Record the answer**; the
  longer explanations are in the classic editor and in the
  [guide for survey authors](../user/survey-authors.md).
- It saves each change in the background. A choice made while it is still
  saving the previous one can be lost; check that the value is still set
  after the page has settled, or reopen the question.

## Browsers

Required in the respondent's browser:

- a secure context (HTTPS or localhost) with
  `navigator.mediaDevices.getUserMedia`;
- `MediaRecorder` with at least one WebM, Ogg, MP4/M4A or WAV container; and
- `fetch`, `FormData` and session storage.

The live level meter and sound checks use the Web Audio API; without it,
recording still works and the sound checks are skipped.

| Browser | Automated tests | Real devices |
| --- | --- | --- |
| Chrome (desktop) | Playwright Chromium in CI | check before each study |
| Edge, Firefox (desktop) | optional local run (`MRQ_CROSS_BROWSER=1`) | check before each study |
| Safari (macOS, iOS) | optional local WebKit run; WebKit on Windows is not Safari | recorder tried by hand on an iPhone with version 2.2.0, not on iPad or Mac; check on a real iPhone before each study |
| Chrome (Android) | none | not tried yet; check on a real phone before each study |

iOS Safari may declare one recording format and write another. The upload
service stores the format it detects in the file, so these uploads succeed.

## Reference Deployment

What we run ourselves, as a guide to sizing, not as a requirement:

- **Setup.** A Docker stack with LimeSurvey, the upload service and Traefik
  on a virtual machine at our institute: 3 CPU cores, 4 GB RAM, 60 GB disk,
  Ubuntu.
- **Use.** About 20 to 30 survey authors; their surveys typically have one to
  three recording questions.

The integration tests let 500 participants with eight short videos each work at
the same time (4,000 uploads in about two minutes on a computer with 4 CPU
cores), and upload the longest recording of every preset once. The Recordings
page always loads the whole list of its survey: with 10,000 recordings that
took 6 seconds, with 20,000 already 20 seconds on the same computer. Many
simultaneous uploads of long videos and a setup without Docker have not been
measured. Plan disk space from the [size limits](configuration.md) and the
retention period, and test under the expected load first.

## Known Limitations

- **Devices.** Phones, tablets and browsers handle recording differently, and
  the automated tests run Chromium on a desktop. What has been tried on real
  devices is listed under [Browsers](#browsers). Run a pretest with the
  devices of your target group before every field start (see the
  [Device Matrix](../developer/testing.md#device-matrix)).
- **Installation without Docker.** We run the system with Docker, and so do
  its tests. The [guide](installation-manual.md) and its example files are
  complete and the Apache configuration was checked for syntax, but we do not
  use this setup ourselves. Try it on a staging server first.
- **New editor.** See [LimeSurvey Editors](#limesurvey-editors).
