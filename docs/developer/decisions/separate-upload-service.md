# Separate Upload Service

## Context

LimeSurvey's own file upload question stores files in its upload folder and
database, with size limits suited to documents. Survey recordings are large
(up to about 120 MB for a five-minute high-quality video), are uploaded from
the respondent's browser while the survey page stays open, and must be
deleted after a retention period.

## Decision

Media goes from the browser directly to a small, framework-free PHP service.
LimeSurvey only stores a signed reference (`rec_s1_...`) as an ordinary
short-text answer. The plugin issues short-lived signed upload grants from
trusted LimeSurvey state; the service verifies them with the shared secret and
never trusts survey or respondent data sent by the browser. The service
knows no respondent identity at all; downloads are named by LimeSurvey's
response ID, which the plugin passes.

## Consequences

- LimeSurvey's database stays small and its exports contain only references.
- The service can be scaled, backed up and cleaned up on its own schedule.
- Plugin and service are deployed separately, so a few rules exist on both
  sides (signing, reference format, recording limits) and must stay equal;
  tests check them against each other.
- Researchers need a way to reach the files: see the
  [Recordings page](recordings-page.md).

## Rejected Alternative: LimeSurvey's Own File Upload Question

Tested on 2026-11-30 against LimeSurvey 7.12.0 with a proof of concept: the
page script posted the recorded blob to LimeSurvey's uploader exactly as its
File upload question (type `|`) does, without core patches. It worked end to
end: LimeSurvey moved the file to its survey folder, enforced "mandatory",
offered single and ZIP downloads under its survey permissions, and deleted
the file with the response or the survey. It was rejected for these findings:

- **Size:** the effective limit is PHP's `upload_max_filesize` of LimeSurvey
  itself, 2 MB in the official image (about 1-2 minutes of Opus audio; a
  3 MiB upload was refused). Video would need much higher PHP and proxy
  limits for the whole LimeSurvey site.
- **Content checks:** only an extension list and libmagic; audio types are
  not allowed by default (each question needs `webm, mp4, m4a`), content
  detected as plain text can pass, and nothing checks that the file is
  decodable media.
- **Binding:** the uploader serves and deletes any final file of a survey by
  its name to any session in that survey, without checking that it belongs to
  the current response (LimeSurvey's own code notes the missing check).
  Random 15-character names are the only protection.
- **Lifecycle:** no deletion after N days (only the daily cleanup of
  temporary uploads); a re-recording either leaves an orphan file or a
  dangling reference; files stay unencrypted even when the answer is
  encrypted; direct access to the files folder is blocked only by Apache's
  `.htaccess`.
- **Dependencies:** the approach relies on undocumented uploader internals
  (URL, parameters, response and answer JSON, hidden inputs), which a
  LimeSurvey update can change.

The advantages it showed (access through LimeSurvey's permissions, downloads
inside LimeSurvey, deletion with the response) are what the
[Recordings page](recordings-page.md) now provides on top of the upload
service.

