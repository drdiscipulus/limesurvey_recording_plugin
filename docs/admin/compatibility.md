# Compatibility Matrix

Versions for release 2.2.1. "CI" means the GitHub Actions workflow
(`.github/workflows/ci.yml`) runs on every change; "integration test" means
the run of `scripts/test-integration.ps1` against a real LimeSurvey stack
before the release (see [Testing](../developer/testing.md#integration-tests)).

## Server Side

| Component | Supported | Tested |
| --- | --- | --- |
| LimeSurvey Community Edition | 7.x | 7.12.1: the integration test, the dev stacks and the production example all use `martialblog/limesurvey:7.12.1-261125-apache`. 7.13.0: the full integration test passed on `martialblog/limesurvey:7.13.0-261130-apache` (2026-12-16, `-LimeSurveyImage`). 7.14.0 (`7.14.0-261208-apache`): CI runs the integration tests on 7.12.1 and 7.14.0 with every change. 7.9.1 (`7.9.1-261102-apache`): the integration test passed on 2026-12-23 with the media check switched off, without the new editor, see [LimeSurvey Editors](#limesurvey-editors). |
| PHP for the plugin (LimeSurvey's PHP) | 8.2 or newer, with `curl` | unit tests in CI on PHP 8.2 and 8.5; integration test on PHP 8.4 (LimeSurvey image) |
| PHP for the upload service, Docker | 8.5 (`php:8.5-apache`, Debian 13) | CI: unit tests, HTTP API tests and image build |
| PHP for the upload service, without Docker | 8.2 or newer | not tested in CI |
| ffmpeg / ffprobe | the version in the image: Debian package `7:7.1.5-0+deb13u1` (ffmpeg 7.1) | CI, with the image; other versions are not tested |
| Database | whatever LimeSurvey supports; the plugin uses no tables of its own | MariaDB 10.11 |
| Docker | Docker Engine with the Compose plugin (`docker compose`) | the Compose examples are validated with `docker compose config` in CI (GitHub `ubuntu-24.04` runner) |
| Reverse proxy | Traefik (Docker examples); Apache 2.4 or nginx (examples without Docker) | the integration tests upload through Traefik 3.7 with the labels of the Docker example; the examples without Docker are not tested in CI |

LimeSurvey 6 is not supported by 2.x. The last release for LimeSurvey 6 was
1.2.0; the 1.x releases are not published in this repository. Other LimeSurvey 7 releases are listed here only after the integration
tests pass on them; how to move to a newer LimeSurvey is described in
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
| Safari (macOS, iOS) | optional local WebKit run; WebKit on Windows is not Safari | check on a real iPhone before each study |
| Chrome (Android) | none | check on a real phone before each study |

iOS Safari may declare one recording format and write another. The upload
service stores the format it detects in the file, so these uploads succeed.

## Reference Deployment

What the system has been run on so far, as a guide to sizing, not as a
requirement:

- **Setup.** A Docker stack with LimeSurvey, the upload service and Traefik
  on a virtual machine at our institute: 3 CPU cores, 4 GB RAM, 60 GB disk,
  Ubuntu.
- **Use.** About 20 to 30 survey authors use this LimeSurvey instance; their
  surveys typically have one to three recording questions. At this level the
  system works well.
- **Versions.** The previous version (1.x) runs there in production with
  ongoing studies. Version 2.2.1 is tested in Docker against LimeSurvey 7.9.1 to 7.14.0
  (see [Testing](../developer/testing.md#integration-tests)); the switch to
  2.x on that machine is still to come.
- **Access to recordings.** Researchers open the recordings directly in
  LimeSurvey, on the survey's Recordings page, with their LimeSurvey
  permissions. No extra tool, account or file share is needed.

The integration tests let 500 participants with eight short videos each work at
the same time (4,000 uploads in about two minutes on a computer with 4 CPU
cores), and upload the longest recording of every preset once. The Recordings
page always loads the whole list of its survey: with 10,000 recordings that
took 6 seconds, with 20,000 already 20 seconds on the same computer. Many
simultaneous uploads of long videos and a setup without Docker have not been
measured. Plan disk space from the [size limits](configuration.md) and the
retention period, and test under the expected load first.

## Known Limitations

- **Devices.** A broad test on different devices is still pending. Version
  2.2.0 was tried by hand on one iPhone (Safari); iPad, Safari on macOS and
  Chrome on Android have not been tested on real devices, and the automated
  tests run Chromium on a desktop. Run a pretest
  with the devices of your target group before every field start (see the
  [Device Matrix](../developer/testing.md#device-matrix)).
- **Installation without Docker.** The [guide](installation-manual.md) and its
  example files are complete and the Apache configuration was checked for
  syntax, but the project's own test setup is Docker. The setup without
  Docker has not been run end to end on a real server.
- **New editor.** See [LimeSurvey Editors](#limesurvey-editors).
