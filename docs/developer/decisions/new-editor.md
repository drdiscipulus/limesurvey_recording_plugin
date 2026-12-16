# Recording Questions: Short Free Text With "Record The Answer", Plus Own Types In The Classic Editor

## Context

LimeSurvey 7.12 makes a new React editor the default. It decides from a list
compiled into its JavaScript bundle which question themes it can edit, and
every custom question theme is missing from that list. The first versions of
the plugin shipped the question types `Audio Recording` / `Video Recording`
as custom themes on the Short free text type; they were read-only in the new
editor. Changing the list would mean patching LimeSurvey's core, which is
ruled out.

## Decision

A recording question is LimeSurvey's own Short free text question with the
plugin attribute "Record the answer" (Off / Audio / Video). Both editors show
plugin attributes, so these questions are fully editable in the new and the
classic editor. One decision point
(`QuestionContextResolver::resolveVariantFromQuestionModel`) decides whether a
question records. The custom question themes were removed: one way to create
a recording question is easier to explain, test and support than two.

### Revisited 2026-12-16: own question types in the classic editor

Authors found "Short text, then Advanced, then Recording, then Record the
answer" too hidden for a feature of its own. The question themes
`mediarecording_audio` / `mediarecording_video` ("Audio recording" / "Video
recording", group "Recordings") are back, for the classic editor, next to the
Short free text way:

- They extend Short free text and only fix the media. Their only own
  attribute repeats "Record the answer" with their media (LimeSurvey 7.13's
  new-editor settings endpoint fails on an extended theme without any
  attribute); the plugin's attributes (`newQuestionAttributes`) apply to every
  Short free text question, so both ways share one settings set, one
  recorder, one storage and the Recordings page.
  `QuestionVariant::fromMarker` counts "Record the answer" only on the core
  theme, so the theme wins over a leftover "Record the
  answer" value; the classic editor hides that switch on theme questions.
- The plugin installs them itself (`QuestionThemeInstaller`: copy from
  `question-themes/` to LimeSurvey's user question theme directory, register
  like the Theme options page; on activation and when the classic question
  editor opens, skipped while a fingerprint of the files is unchanged), so
  administrators still deploy one folder.
- The new editor still cannot edit them: it shows such a question as "not
  supported in the new editor yet" and its settings are read-only there. The
  survey runs; authors edit the question in the classic editor. The new
  editor keeps the Short free text way, the only one it allows.

## Consequences

- Authors create recording questions the same way in both editors.
- The plugin adds its attributes to every Short free text question; the classic
  editor hides all but "Record the answer" until a question records
  (`media-recording-admin.js`).
- The new editor shows captions but no help texts, so information authors
  must see (for example the retention period) goes into the caption.
- Installations coming from a 1.3.0 release candidate convert their theme-based questions once
  before updating (see [Updating](../../admin/upgrade.md)).
