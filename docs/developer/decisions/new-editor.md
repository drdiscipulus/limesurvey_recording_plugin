# Recording Questions: Short Free Text With "Record The Answer"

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

## Consequences

- Authors create recording questions the same way in both editors.
- The plugin adds its attributes to every Short free text question; the classic
  editor hides all but "Record the answer" until a question records
  (`media-recording-admin.js`).
- The new editor shows captions but no help texts, so information authors
  must see (for example the retention period) goes into the caption.
- Installations coming from a 1.3.0 release candidate convert their theme-based questions once
  before updating (see [Updating](../../admin/upgrade.md)).
