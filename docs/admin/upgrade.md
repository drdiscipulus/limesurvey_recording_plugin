# Updating

This page covers updates of the plugin and the upload service, updates of
LimeSurvey itself, and the one-time migration from 1.2.0. The commands use
the names from the installation guides: `/opt/limesurvey_recording_plugin`
for the deployment files, a LimeSurvey container named `limesurvey`, and the
`$COMPOSE` command defined in [Installation With Docker](installation-docker.md#3a-new-server).
Your environment file is `limesurvey-stack.env` (new server) or the `.env` of
your existing stack.

## Before Every Update

1. Read the [changelog](../../CHANGELOG.md) for every version you skip.
2. Back up the LimeSurvey database, LimeSurvey's `upload/` directory (it
   contains the plugin), your environment file or `/etc/media-recording/`,
   and both storage directories (`recordings` and `recording-state`). See
   [Privacy](privacy.md#backups-and-restore).
3. Download and check the new release files as in
   [step 1 of the installation](installation-docker.md#1-get-the-files).

## Update With Docker

1. Replace the deployment files:

   ```bash
   sudo rm -rf /opt/limesurvey_recording_plugin.old
   sudo mv /opt/limesurvey_recording_plugin /opt/limesurvey_recording_plugin.old
   sudo mkdir /opt/limesurvey_recording_plugin
   sudo cp -r /tmp/mrq/media-recording-deployment-<version>/. /opt/limesurvey_recording_plugin/
   ```

2. Compare the new `limesurvey-stack.env.example` with your environment file
   and add new variables. On a new-server setup, also compare the new
   `docker-compose.limesurvey-with-media-recording.yaml` with your copy
   (at least the image tag `limesurvey-media-recording-upload:<version>`).
   Keep your volume lines for LimeSurvey's `upload` and `plugins`: since
   2.0.0 the example uses named volumes, but an existing installation with
   `./upload` and `./plugins` keeps them (they already contain LimeSurvey's
   files).
3. Rebuild and restart:

   ```bash
   $COMPOSE config --quiet
   $COMPOSE build --pull
   $COMPOSE up -d
   ```

4. Replace the plugin: Configuration → Plugins → Upload & install with the
   new `MediaRecordingQuestion-<version>.zip`. Then flush the published
   assets so browsers load the new scripts:

   ```bash
   docker exec limesurvey php application/commands/console.php flushassets
   ```

5. Check as described under [After Every Update](#after-every-update).

## Update Without Docker

1. Replace the deployment files in `/opt/limesurvey_recording_plugin` as
   above. The storage under `/srv/media-recording` is not touched.
2. Compare the new `deploy/without-docker/*.env.example` files with
   `/etc/media-recording/*.env`, and the new `.conf`, `.service` and `.timer`
   files with your copies. Add new variables to **both** places: the
   environment file and the web server (`SetEnv` or `env[...]`).
3. Reload the web server and php-fpm, and systemd if units changed:

   ```bash
   sudo systemctl daemon-reload
   sudo systemctl reload apache2        # or: nginx
   sudo systemctl reload php8.3-fpm     # if php-fpm is used
   ```

4. Replace the plugin (upload the ZIP in LimeSurvey, or unpack it into
   `upload/plugins/MediaRecordingQuestion`) and flush the assets:

   ```bash
   cd /var/www/limesurvey && sudo -u www-data php application/commands/console.php flushassets
   ```

5. Check as described below.

## After Every Update

- `/health` answers `"status":"ready"`, both publicly and from LimeSurvey
  (see the checks in the installation guides).
- A test recording can be saved on a computer and on a phone.
- The survey's Recordings page lists the recording and downloads it.
- `mediarecording orphans` without `--apply` runs without errors.
- Since 2.2.0: the classic question editor offers the question types
  **Audio recording** / **Video recording** (group "Recordings"). The plugin
  installs them the first time the classic question editor opens after the
  update; if they are missing, LimeSurvey's log has a warning from
  `plugin.MediaRecordingQuestion` (see
  [Operations](operations.md#recording-questions)).

To roll back, restore the previous deployment files
(`/opt/limesurvey_recording_plugin.old`), the previous environment file and
plugin directory, rebuild or reload, and flush the assets. Recordings and
saved answers stay valid in both directions, except across the 1.2.0
migration below.

## Updating LimeSurvey

LimeSurvey updates can break the plugin without a change in this project.
The production example pins an exact LimeSurvey image,
`martialblog/limesurvey:7.12.1-261125-apache`. The tested LimeSurvey version
is listed in the [Compatibility Matrix](compatibility.md).

To move the pin:

1. Check the [Compatibility Matrix](compatibility.md) of the plugin version
   you run (or of a newer plugin release) for the target LimeSurvey version.
2. Back up the database and LimeSurvey's `upload/` directory. LimeSurvey
   migrates its database on the first start of the new version; going back
   needs the database backup.
3. Try the new version on a copy of the stack first, if you can.
4. Change the tag in your Compose file (`image:` of the LimeSurvey service),
   then:

   ```bash
   $COMPOSE pull limesurvey
   $COMPOSE up -d limesurvey
   docker exec limesurvey php application/commands/console.php flushassets
   ```

5. Test:
   - create and edit a recording question in the new and in the classic
     editor ("Record the answer" visible, settings saved);
   - record, save, replace and delete a recording in a survey, on a phone and
     on a desktop browser;
   - "Resume later", Previous/Next and a page reload keep the saved answer;
   - the Recordings page: entry on the Responses page and in the Tools menu,
     single and ZIP download, delete, and access for a user with only
     *Responses: read*;
   - `mediarecording orphans` without `--apply`.

Without Docker, follow LimeSurvey's own update procedure and keep the
`upload/` directory; the plugin lives in `upload/plugins/`. Then flush the
assets and run the same tests.

Update the upload service image regularly too: `$COMPOSE build --pull`
picks up PHP patch releases of `php:8.5-apache`. A failing build because of
the ffmpeg pin is expected after a Debian security update; see
[Operations](operations.md#media-check-ffmpeg).

## Coming From 1.2.0 Or A 1.3.0 Release Candidate

Version 2.0.0 changes how recording questions are defined, how the plugin is
configured and how files are named. 1.3.0 was published only as release
candidates; 1.2.0 is the previous release (the 1.x releases are not published
in this repository). 2.0.0 supports LimeSurvey 7 only; stay on 1.2.0 while
LimeSurvey 6 runs.

### What Changes

| Topic | 1.2.0 / 1.3.0 RC | 2.0.0 |
| --- | --- | --- |
| Recording question | question types `Audio Recording` / `Video Recording` (question themes `mediarecording_audio`, `mediarecording_video`); the 1.3.0 RC also had "Record the answer" | only a Short free text question with **Record the answer** = audio or video |
| Plugin configuration | plugin settings in LimeSurvey (endpoint, secret, grant lifetime, and more in the 1.3.0 RC) or environment variables | environment variables only; the plugin settings are ignored |
| Download names | `<identity>_<question code>...`, identity from the `respondentid` question | `<response ID>_<question code>.<ext>`; `no-response_<question code>_<reference>.<ext>` without a submitted response |
| Respondent identity | `respondentid` question, identity fields in the upload grant, the metadata and `recordings.csv` | removed; `recordings.csv` has a `response_id` column |
| Size limits | `MEDIA_RECORDING_AUDIO_MAX_BYTES`, `MEDIA_RECORDING_VIDEO_MAX_BYTES` | removed; limits follow from `MEDIA_RECORDING_MAX_DURATION_SECONDS` and the quality presets |
| Researcher access | File Browser container (`recordings-browser`) | the survey's Recordings page in LimeSurvey |
| Orphan cleanup, media check | – | daily `mediarecording orphans` job; ffmpeg checks every upload |
| Retention variables | `RECORDINGS_RETENTION_DAYS`, `RECORDINGS_CLEANUP_INTERVAL_SECONDS` | renamed to `MEDIA_RECORDING_RETENTION_DAYS`, `MEDIA_RECORDING_CLEANUP_INTERVAL_SECONDS`; the old names are no longer read (without the new one the service reports itself not ready) |

Saved answers (`rec_s1_...`) and stored recordings stay valid. Files stored
by 1.2.0 keep their old paths in the storage directory, which contain the
respondent identity, until the retention cleanup deletes them. Downloads get
the new names.

### Steps For A 1.2.0 Installation

> **Since 2.2.0** the question types `Audio recording` / `Video recording` come back for the
> classic editor under the same theme names `mediarecording_audio` /
> `mediarecording_video`, and the plugin installs them itself, replacing the
> 1.x theme files (other files left in those theme folders are not used). A
> 1.x question with one of these types then records again without step 4.1
> and step 5; its maximum duration and re-recording settings use the same
> names as in 1.x. This has not yet been tried with a real 1.2.0 survey:
> check each question in the survey preview.

The console commands `convert` and `presets` do not exist in 1.2.0 or 2.0.0,
so recording questions are converted by hand after the update. Until a
question is converted, respondents see a plain text field instead of the
recorder. Do the update when no active survey uses recording questions, or
convert the questions of active surveys right after it.

1. **Before the update**, note every survey and question that uses the
   question type `Audio Recording` or `Video Recording`, and the values of
   the plugin settings (Configuration → Plugins → MediaRecordingQuestion).
2. Move the configuration to environment variables: endpoint, secret and
   grant lifetime from the plugin settings, plus the new variables
   `MEDIA_RECORDING_SERVICE_INTERNAL_URL`,
   `MEDIA_RECORDING_MAX_DURATION_SECONDS` and `MEDIA_RECORDING_ORPHAN_HOURS`.
   Remove `MEDIA_RECORDING_AUDIO_MAX_BYTES`, `MEDIA_RECORDING_VIDEO_MAX_BYTES`
   and all `RECORDINGS_BROWSER_*` variables. Compare with
   `limesurvey-stack.env.example` and the
   [Configuration Reference](configuration.md).
3. With Docker, put LimeSurvey on the same network as the upload service
   (see [step 3b of the installation](installation-docker.md#3b-existing-limesurvey-stack)),
   then update as described under [Update With Docker](#update-with-docker).
   Add `--remove-orphans` to `up -d` once, so the `recordings-browser`
   container is removed. After a check, delete the `./filebrowser/`
   directory: it holds only File Browser accounts, no recordings.
4. Convert each recording question in LimeSurvey's classic question editor:
   1. set **Question theme** in the question's general settings back to the
      default theme of Short free text;
   2. in the advanced settings, section **Recording**, set **Record the
      answer** to **Audio recording** or **Video recording**;
   3. check **Quality**: every converted question starts as **Standard**
      (video 360p). Choose **High** where the study needs 720p video or
      acoustic voice analysis. Max duration and Allow re-record keep their
      values;
   4. save and check the question in the survey preview.

   The Recordings page of each survey warns about questions that have
   recordings but no longer record; use it to find questions you missed.
5. Uninstall the question themes `mediarecording_audio` and
   `mediarecording_video` (Themes → Question themes).
6. The `respondentid` Equation question is no longer used. It does no harm;
   remove it from surveys that are not active if you like. Scripts that
   parsed the old file names or the `identity` columns of `recordings.csv`
   must use the response ID instead.
7. Install the daily orphan cleanup
   ([Docker](installation-docker.md#6-orphan-cleanup-job),
   [without Docker](installation-manual.md#7-scheduled-jobs)) and run the
   checks under [After Every Update](#after-every-update).

### Steps For A 1.3.0 Release Candidate

The release candidates have the console commands `convert` and `presets`.
Run them **before** the update, with the release candidate still installed.
They change only the question theme and the question settings; answers and
recordings stay. Replace `123456` with each survey ID and run the dry run
first:

```bash
docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
  limesurvey php application/commands/console.php mediarecording convert --sid=123456 --to=attribute --dryRun
docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
  limesurvey php application/commands/console.php mediarecording convert --sid=123456 --to=attribute
docker exec -e YII_CONSOLE_COMMANDS=/var/www/html/upload/plugins/MediaRecordingQuestion/commands \
  limesurvey php application/commands/console.php mediarecording presets --apply
```

`presets --apply` stores the quality preset of questions created before the
presets existed. Then follow steps 2, 3 and 5 to 7 of the 1.2.0 list; step 4
is done by `convert`. If you set values in the plugin settings of the release
candidate (endpoint, secret, grant lifetime, service URL, duration cap,
preset values, orphan waiting time), move them to environment variables.
