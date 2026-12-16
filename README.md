# MediaRecordingQuestion for LimeSurvey

`MediaRecordingQuestion` adds audio and video recording answers to
LimeSurvey 7. Respondents record in the browser; the recordings are stored by
a separate upload service, outside the LimeSurvey database and its public
upload folders, and researchers download them on a Recordings page protected
by LimeSurvey's survey permissions.

![Recordings page](docs/images/recordings-page.png)

## Repository Contents

| Part | Path | Runs where |
| --- | --- | --- |
| LimeSurvey plugin | `plugin/MediaRecordingQuestion/` | inside LimeSurvey (PHP, browser JavaScript) |
| Upload service | `upload-service/php/` | its own PHP web root (framework-free, with ffmpeg) |
| Retention cleanup job | `upload-service/php/bin/cleanup.php` | container loop, systemd timer or cron |
| Docker deployment example (Traefik) | `deploy/ubuntu-traefik-limesurvey/` | production starting point |
| Examples without Docker (Apache, nginx, php-fpm, systemd) | `deploy/without-docker/` | production starting point |
| Local demo and development stacks | `dev/` (see [dev/README.md](dev/README.md)) | development only |
| Tests | `tests/`, `upload-service/php/tests/` | development and CI |
| Documentation | `docs/` | survey authors, administrators, developers |

## Features

- Record, preview, discard, re-record, save and delete recordings in the
  browser, with a live microphone level meter and no-sound warnings. The
  buttons are safe on touch screens: fixed places and labels, destructive
  actions in their own row and confirmed in the page, no stray double taps.
- Recording questions: the question types **Audio recording** / **Video
  recording** in LimeSurvey's classic editor, or a Short free text question
  with the setting **Record the answer** (audio or video), the way that also
  works in LimeSurvey 7's new editor.
- Two quality presets per medium (Standard, High) and one duration cap;
  upload size limits follow from them.
- An optional technical check that screens out devices that cannot record.
- A **Recordings** page per survey, built like the Responses page: filter,
  sort, 5 to 500 rows per page, single and ZIP downloads, delete. Access
  follows the survey permissions *Responses: read* and *Responses: delete*.
  It opens from the classic Responses page and the survey's Tools menu
  ([how to get there](docs/user/survey-authors.md#accessing-recordings)).
- Downloads are named `<response ID>_<question code>.<ext>`; the upload
  service itself stores no respondent identity.
- Every upload is checked and remuxed with ffmpeg (no re-encoding, metadata
  removed, real duration measured).
- Disk protection: new participants are paused before the disk runs full;
  administrators are mailed once per incident.
- Retention: recordings are deleted a configured number of days after
  upload; replaced takes when the response is submitted; recordings without a
  submitted response by a scheduled job.
- Respondent texts in English and German; admin texts in English, German and
  informal German.

## Deployment

```mermaid
flowchart LR
  B["Browser<br/>(respondent, researcher)"]
  P["Reverse proxy<br/>(HTTPS)"]
  LS["LimeSurvey + plugin"]
  DB[("LimeSurvey database")]
  US["Upload service"]
  V[("Storage volume<br/>recordings + state")]
  C["Retention cleanup<br/>(scheduled)"]
  O["Orphan clean-up<br/>mediarecording orphans (scheduled)"]
  B -->|"survey, Recordings page"| P
  B -->|"/mrq-upload: uploads"| P
  P --> LS
  P --> US
  LS --- DB
  LS -->|"internal network:<br/>admin API"| US
  US --- V
  C --- V
  O --> LS
```

1. The plugin renders a recording question with a short-lived upload grant
   signed with a secret it shares with the upload service.
2. The browser uploads the recording through the reverse proxy to the upload
   service, which checks the grant and the file and stores it.
3. The signed reference the service returns (`rec_s1_...`) is saved as the
   LimeSurvey answer.
4. The Recordings page fetches list, files and ZIPs from the upload service's
   admin API over the internal network; the admin API is not reachable
   through the proxy.

Two scheduled jobs belong to every installation:

- **Retention cleanup** (`cleanup.php --once`, upload-service side): deletes
  recordings after `MEDIA_RECORDING_RETENTION_DAYS`. The Docker examples run it in
  a container; without Docker use the systemd timer or cron.
- **Orphan clean-up** (`mediarecording orphans --apply`, LimeSurvey side):
  deletes recordings that no submitted response refers to. Run it daily from
  cron or the systemd timer.

## Requirements

- LimeSurvey 7 (integration-tested with 7.12.1 and 7.13.0). LimeSurvey 6 is not
  supported; the older 1.x releases are not published in this repository.
- PHP 8.2 or newer with the curl extension for the plugin; PHP 8.2 or newer,
  ffmpeg and ffprobe for the upload service (the Docker image uses PHP 8.5).
- HTTPS for the survey: browsers allow recording only in a secure context.
- Browsers with `getUserMedia` and `MediaRecorder`; see
  [Compatibility](docs/admin/compatibility.md).

## Where It Runs

The system was developed for and is used at our institute: a Docker stack
(LimeSurvey, upload service, Traefik) on a small virtual machine with 3 CPU
cores, 4 GB RAM and 60 GB disk, used by about 20 to 30 survey authors with
typically one to three recording questions per survey. The previous version
(1.x) runs there with ongoing studies; 2.2.0 is tested in Docker against
LimeSurvey 7.12.1 and 7.13.0, and the switch to 2.x there is still to come.
Researchers get their recordings directly in LimeSurvey, on the Recordings
page with their LimeSurvey permissions, without any extra tool. Details:
[Reference Deployment](docs/admin/compatibility.md#reference-deployment).

## Known Limitations

- A broad test on different devices is still pending: Safari (iPhone, iPad,
  Mac) and Chrome on Android have not been tested on real devices. Run a
  pretest with your target group's devices before every field start.
- The installation without Docker is documented and its examples were
  checked, but the project's own test setup is Docker; it has not yet been
  run end to end on a real server.
- LimeSurvey's new editor shows no help texts and saves in the background;
  see [LimeSurvey Editors](docs/admin/compatibility.md#limesurvey-editors).

## Documentation

- **Try it locally:** [dev/README.md](dev/README.md)
- **Install:** [With Docker](docs/admin/installation-docker.md) ·
  [Without Docker](docs/admin/installation-manual.md) ·
  [Configuration Reference](docs/admin/configuration.md)
- **Run and update:** [Operations](docs/admin/operations.md) ·
  [Updating](docs/admin/upgrade.md) ·
  [Troubleshooting](docs/admin/troubleshooting.md)
- **Security and privacy:** [Security Model](docs/admin/security-model.md) ·
  [Privacy](docs/admin/privacy.md) · [Security Policy](SECURITY.md)
- **Build surveys:** [Guide For Survey Authors](docs/user/survey-authors.md)
  (German: [Anleitung für Studienautor:innen](docs/user/survey-authors.de.md))
- **Change the code:** [Architecture](docs/developer/architecture.md) ·
  [Testing](docs/developer/testing.md) · [Contributing](CONTRIBUTING.md) ·
  [AGENTS.md](AGENTS.md)

All pages are listed in [docs/README.md](docs/README.md).

## Releases

Each release contains `MediaRecordingQuestion-<version>.zip` (the plugin),
`media-recording-deployment-<version>.zip` (upload service, deployment
examples, documentation) and `SHA256SUMS`. Changes are listed in the
[Changelog](CHANGELOG.md). Report vulnerabilities as described in
[SECURITY.md](SECURITY.md).

Maintainers: see [MAINTAINING.md](MAINTAINING.md).

## License

GPL-3.0-only. See [LICENSE](LICENSE).
