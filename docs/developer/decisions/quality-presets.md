# Quality Presets

## Context

Earlier versions exposed many technical settings per question (resolution,
frame rate, bit rate, sample rate, channel count, audio processing, file size,
timer, status text). Authors could not judge them, and some combinations
produced files the server refused.

## Decision

Authors choose a medium and **Standard** or **High**:

| Preset | Capture and encoding | Use |
| --- | --- | --- |
| Audio Standard | Opus mono 48 kbit/s, browser processing on | transcription, listening |
| Audio High | Opus mono 128 kbit/s, echo cancellation, noise suppression and gain control off | acoustic voice analysis |
| Video Standard | 360p, 24 fps, 500 kbit/s plus Audio Standard | seeing who speaks |
| Video High | 720p, 30 fps, 2.5 Mbit/s plus Audio Standard | facial expression analysis |

One operator duration cap (`MEDIA_RECORDING_MAX_DURATION_SECONDS`, default
300 seconds) applies to all presets. The size ceiling per upload is derived:
cap × bit rate / 8 × 1.25 + 1 MiB. Every request is capped at 200 MB by the
proxy and PHP. A question without a valid preset uses Standard.

## Consequences

- Operators configure minutes, not megabytes.
- The preset travels in the signed upload grant, so the service enforces the
  matching ceiling.
- The plugin and the service each compute the limits; their formulas and
  defaults must stay identical.
- Browsers treat requested settings as wishes, so each recording stores what
  the devices actually delivered.
