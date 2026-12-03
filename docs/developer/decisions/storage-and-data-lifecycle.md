# Protecting Storage And Data

## Context

Participants are often paid (for example on Prolific). A study that admits
participants while the server cannot store their recordings wastes money and
participants' time. Uploaded files come from untrusted browsers. Re-recorded
and abandoned takes would otherwise stay until the retention period ends.

## Decisions

- **Disk pause.** Below `MEDIA_RECORDING_MIN_FREE_GB` the upload service
  reports `paused`; the plugin shows new participants of recording surveys
  LimeSurvey's own "temporarily unavailable" page before the first question,
  without changing the survey. Participants already inside finish; below a
  lower hard reserve uploads are refused. Administrators get one mail per
  incident. An unreachable service never blocks participants.
- **Media check.** Every upload is remuxed by ffmpeg with stream copy (no
  re-encoding), metadata is dropped, the real duration is measured, and
  unreadable files, unexpected codecs and over-long recordings are refused.
  The ffmpeg version is pinned in the image.
- **Discarded takes.** A replaced take is hidden at once and deleted when the
  response is submitted, because only then has LimeSurvey stored the final
  reference. Deleting earlier could leave a saved answer without its file.
- **Orphans.** Recordings that no submitted, saved or resumable response
  refers to are deleted by a scheduled console command after a waiting time.

## Consequences

- The upload image includes ffmpeg (a larger image and a pinned package).
- Operators schedule the orphan command and keep the cleanup job running.
- Leftovers after failures are removed by the orphan command, at the latest
  by retention.
