# Guide For Survey Authors

For survey authors who add audio or video answers to a LimeSurvey survey.
A German version is [Anleitung für Studienautor:innen](survey-authors.de.md).

## Adding A Recording Question

Respondents record in the browser; the recording is uploaded to a separate
server and LimeSurvey stores a short signed reference such as `rec_s1_...`.
How you create a recording question depends on the editor. Both ways give
the same recorder, settings, files and Recordings page.

**Classic editor (recommended).** It has its own question types:

1. Add a question and choose **Audio recording** or **Video recording** in
   the question type list (group **Recordings**).
2. Enter the question text and set **Mandatory** if a recording is required.
3. The recording settings (see below), including the technical check, are in
   the section **Recording**.

![Question types Audio recording and Video recording in the classic editor](../images/create-classic-editor.png)

**New editor (the default in LimeSurvey 7).** It offers only LimeSurvey's own
question types, so a recording question is a **Short text** question with the
setting **Record the answer**:

1. Add a question and choose **Short text**.
2. Enter the question text and set **Mandatory** if a recording is required.
3. Switch the settings on the right to **Advanced**, open the section
   **Recording** at the bottom and set **Record the answer** to **Audio
   recording** or **Video recording**.

![Record the answer on a Short text question in the new editor](../images/create-new-editor.png)

In both editors the question itself shows a text field; the recorder appears
when the survey runs, so check the result in the survey preview.

A question created as **Audio recording** or **Video recording** opens in the
new editor as "not supported in the new editor yet": edit it in the classic
editor (the new editor's **Back to classic editor** button). The survey runs
either way. A Short text question with **Record the answer** can be edited in
both editors.

**Note on the new editor.** It shows the captions of the settings but not
their help texts (the explanations are in this guide and in the classic
editor). It saves every change in the background: make one change at a time,
and if a setting looks unchanged after the page has settled, set it again or
reopen the question.

If "Record the answer" stays **Off (text answer)**, the question is an
ordinary text field. The survey's **Recordings** page warns when no question
of the survey records, and its question filter shows the medium and quality
of every question that has recordings, so a forgotten switch is easy to spot.

The recorder follows the survey language. English and German are included;
other languages fall back to English.

## What Respondents See

1. `Start`, then allow microphone (and camera) access.
2. Devices are prepared, a 3–2–1 countdown runs, then recording starts with a
   timer. A green level bar ("Microphone") moves while they speak.
3. `Finish` ends the take. `Preview`/`Pause` plays it back, `Discard` starts over.
4. `Save` uploads it. "Recording saved." confirms success.
5. Afterwards `Replace` records a new version (the saved one stays valid until
   the replacement is saved) and `Delete` removes the recording from the server
   after a confirmation.

The buttons are laid out for phones and tablets. Forward actions (`Start`,
`Pause`/`Resume`, `Preview`, `Finish`, `Save`, `Replace`) sit in the upper
row, each always in the same place. The actions that lose a take or a saved
recording (`Cancel` while the devices start, `Discard`, `Delete`) sit apart in
a muted row below a line, so a double tap can never hit them instead of the
button tapped before. A button that has just appeared ignores taps for a
fraction of a second (keyboard use is not delayed), and `Discard` and `Delete`
ask in a dialog whose confirming button is briefly disabled, with "Keep
recording" preselected.

Saving always needs the click on `Save`, also when the maximum duration ends
a take. Continuing with an unsaved take shows "Please save or discard your
recording before continuing." LimeSurvey's own mandatory message disappears
once a recording is saved.

A take that was not saved is lost when the page is reloaded or closed; the
browser asks before that. The recorder then shows "Your last recording was not
saved. Please record again." and starts from the beginning. A recording that
was saved before stays.

### Sound warnings

- During recording, "We cannot hear anything ..." appears after five seconds
  without sound and disappears as soon as sound arrives.
- After `Finish`, a take without sound shows "No sound was detected in your
  recording ...". Respondents can still save it, but are asked to check their
  microphone and record again.

Silent recordings are almost always a muted or wrong microphone; the warnings
make respondents notice during the survey instead of afterwards.

### Upload problems

Failures show a plain message plus an error code, for example
"(Error code: INVALID_MEDIA)". When respondents send a screenshot, the code
tells the administrator what happened. `Save` is offered again only where
retrying can help (connection or server problems); otherwise the message says
what to do, such as recording again or reloading the page.

## Showing The Task Only After Recording Starts

Respondents who see the task before they record can prepare an answer, or
have one written for them, and read it out. To show the task only once the
recording runs, put it into an element with the class `mrq-prompt` in the
question text (source view of the editor):

```html
<p>Click Start. Your task appears as soon as the recording begins.</p>
<div class="mrq-prompt">
  <p>Think of the last time a customer paid an invoice much too late.
  What did you do first that day?</p>
</div>
```

Everything outside the element stays visible. The task appears after the
3–2–1 countdown and stays visible afterwards (also for a new take, after a
reload with a saved recording, and when the browser cannot record). Combine
it with LimeSurvey's own features, for example piping earlier answers into
the task or drawing it from a pool by equation. The task is still contained
in the page source: it keeps people from preparing, not a program that reads
the page.

## Conditions On Recordings

Other questions can depend on a recording. The condition
`!is_empty(VOICE)` (with the code of the recording question) is true as soon as
a recording is saved and false again after it is deleted, also for questions on
the same page. If a condition hides a recording question while somebody
records, the recording stops and the microphone and camera are switched off.

## Technical Check

Recording problems should surface before respondents invest time in the
study. Place a short recording question at the start of the survey and switch
on "Use as technical check" in its `Recording` settings. Write the
question text yourself, for example:

> Short technical check before we start: please click Start and say "one, two,
> three, four, five". Then click Finish and Save.

The check passes only with a saved take of at least 3 seconds (fixed) that
contains audible sound; otherwise `Save` stays hidden and a hint explains what
to fix. Respondents then see "Technical check passed. You can continue."

When a technical problem is proven (the browser cannot record, no microphone,
the recording format is rejected, two silent attempts, repeated device or
upload failures), an "End study" button appears. Denying microphone access
does not count, so the check cannot be skipped that way. After confirming,
the respondent is screened out:

- With a **Screen-out URL** (setting of the check question) the respondent is
  redirected there, for example to your panel's screen-out link. Placeholders
  work as in the survey end URL; for a URL parameter such as
  `{PASSTHRU:PROLIFIC_PID}` add the parameter under the survey's
  `Panel integration` first.
- Without a URL a closing message explains that a technical requirement is not
  met.

The response stays incomplete and its answer to the check question is
`TECHFAIL:<reason>` (for example `TECHFAIL:NO_SOUND`), so these cases are easy
to filter in exports. Check recordings are stored like other recordings.

## Recording Settings

Both editors show the same settings.

| Setting | Meaning | Default |
| --- | --- | --- |
| Record the answer | Off (text answer), Audio recording, Video recording | Off (text answer) |
| Max duration (seconds) | recording stops for review at this length; at most the server limit (usually 300 s) | 120 audio, 180 video |
| Min duration (seconds) | a shorter take cannot be saved; respondents see "Your recording is shorter than … seconds" and record again. Checked in the browser only | empty (no minimum) |
| Allow re-record | offer `Replace` after saving | on |
| Quality | Standard or High, see below | Standard |
| Use as technical check, Screen-out URL | see [Technical Check](#technical-check) | off, empty |

Everything else is fixed: timer and status are shown, the technical check
needs 3 seconds with sound, and the file size limit follows from duration and
quality.

| Quality | Audio question | Video question | Use it for |
| --- | --- | --- | --- |
| Standard | Opus mono 48 kbit/s, echo cancellation, noise suppression and gain control on (about 0.36 MB per minute) | 360p, 24 fps, about 500 kbit/s (about 4 MB per minute) | transcription (for example Whisper), listening, seeing that a real person speaks |
| High | Opus mono 128 kbit/s, **no** browser processing (about 1 MB per minute) | 720p, 30 fps, about 2.5 Mbit/s (about 19 MB per minute) | acoustic voice analysis (Praat, openSMILE: pitch, jitter, shimmer, formants); facial expression analysis |

Choose **High only for analysis**. Audio High sounds worse than Standard in
noisy rooms because the browser no longer filters noise and echo; ask
respondents to use a quiet room and, if possible, headphones. For Video High
ask for a frontal face and light from the front, and keep takes to 1-2
minutes. The Recordings page shows for every recording what the devices
actually delivered (resolution, frame rate, sample rate, processing), because
browsers treat the requested settings as wishes.

Next stays clickable; LimeSurvey's mandatory validation handles empty
required answers.

### How long recordings are kept

The editors state the retention period of your server: the setting reads,
for example, **Record the answer (deleted after 60 days)** in the new and the classic
editor, and the classic question editor adds a notice "Recordings are deleted
automatically 60 days after upload" (also in the setting's help). The same
notice is at the top of the Recordings page. Download what you need before
that date; deleted recordings cannot be restored. If the period cannot be
read from the upload service, the notice says so instead of showing a number.

When a respondent records again, only the take in the submitted answer is
kept; the replaced takes are deleted when the response is submitted.

Recordings without a submitted response are deleted too, usually after two
days: from respondents who left the survey, chose "Exit and clear survey" or
met a full quota, and from responses you deleted. Unfinished responses that
can still be continued ("Resume later" or an access code) keep theirs.

**Before you delete a survey,** delete its recordings on the Recordings page.
Afterwards that page is gone, and the files stay on the server until the
retention period ends.

## Accessing Recordings

The **Recordings** page of a survey can be reached in three ways:

- on the classic **Responses** page (survey menu **Responses** in the classic
  interface), the **Recordings** button at the top;
- on the survey's classic settings pages, the **Tools** menu, entry
  **Recordings**;
- from the new editor: its own Responses page has no link to the recordings,
  so click **Back to classic editor** at the top and use one of the two entries
  above, or bookmark the page's address, for example
  `https://survey.example.org/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=123456`
  (with your server and survey ID).

You need permission to read the survey's responses; ask the survey owner or
the LimeSurvey administrator if the entry is missing. The page works like the
Responses page:

- the breadcrumb reads *Responses and statistics / Recordings*, and
  **Back to responses** returns there;
- one line on top states when recordings are deleted automatically, next to
  **Download all recordings as ZIP**;
- the table shows response ID, question, upload time, size, duration and
  the deletion date (highlighted with seven days or fewer left); the headers
  of the two dates name their time zone (UTC unless the administrator set
  another one); the info icon next to the question shows what the devices
  delivered (resolution, sample rate, processing), `recordings.csv` has it in
  full;
- the row under the column headers filters by response ID and question;
  click a column header to sort (response ID, question, upload time, size,
  duration);
- at the bottom: "Displaying 1-20 of N result(s)", rows per page (5, 10, 20,
  50, 100, 250 or 500; 20 by default) and the pager; filters, sorting and
  page size are kept while paging;
- the **...** menu of a row downloads or deletes that recording; tick rows
  (or all with the box in the header) to **Download selected as ZIP** or
  **Delete selected**.

![The Recordings page with filters, the action menu and the pager](../images/recordings-page.png)

Tick rows to download or delete several recordings at once:

![Selection with bulk actions](../images/recordings-selection.png)

Deleting needs the permission to delete responses and asks for confirmation;
deleted recordings disappear from the list (the upload service's log keeps
who deleted what). The page follows your LimeSurvey admin language (German or
English). There is no playback in the page: download and use your own
tools.

Downloaded files are named `<responseId>_<questionCode>.<ext>`, for example
`42_interview.webm`: the LimeSurvey response ID that holds the recording and
the code of the recording question. A recording without a saved answer is
named `no-response_<questionCode>_<id>.<ext>`, where `<id>` is the random part
of its reference. You can also download after the survey was deactivated, and
after it was activated again: recordings of a pilot then stay in the list
beside those of the main study, with the response IDs of LimeSurvey's archived
responses. To keep them apart, download or delete the pilot recordings before
you activate the survey for the main study. To match recordings to a panel or
participant ID, keep that ID in the survey (for example through the survey's
panel integration) and join on the response ID in the LimeSurvey export.

The ZIP also contains `recordings.csv` with one row per file: the file name,
the reference stored as the answer (`rec_s1_...`), the response ID, the
question, media and file type, size, duration, upload time and deletion date
(both in UTC, ISO 8601, for example `2026-12-02T14:05:00+00:00`), a SHA-256
checksum, the quality and what the devices delivered. A take
that a respondent replaced by recording again is not listed and is deleted
when the response is submitted.

Recordings are deleted automatically after the server's retention period,
counted from upload. Download research files before that deadline; the
reference stays in LimeSurvey after the file is gone.

## Before Launching A Study

A broad test on different devices is still pending: version 2.2.0 was tried
by hand on one iPhone (Safari); iPad, Mac and Chrome on Android have not been
tested on real devices yet.
Run a pretest before every field start. Create a small test response on every
device type your respondents use:

| Device | Technical check passes | Recording saved | Level bar moves |
| --- | --- | --- | --- |
| iPhone (Safari) | | | |
| Android (Chrome) | | | |
| Computer (Chrome/Edge or Firefox) | | | |

Also confirm once with a muted microphone that the warnings and, on a check
question, "End study" appear. Then check that the downloaded files carry the
expected response IDs and question codes, an authorized researcher can
download the test files, and the retention period fits the project plan.

Contact the server administrator when "Record the answer" is missing, uploads
fail repeatedly or the retention period needs to change.
