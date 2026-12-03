# Design Decisions

Short records of decisions that shape the code, with their reasons and
consequences. They explain *why*; how things work today is described in the
[Architecture](../architecture.md) and the admin documentation.

| Record | Topic |
| --- | --- |
| [Separate upload service](separate-upload-service.md) | why media does not go through LimeSurvey, and the rejected file-upload alternative |
| [Recording questions](new-editor.md) | why a recording question is a Short free text question with "Record the answer" |
| [Recordings page inside LimeSurvey](recordings-page.md) | researcher access with LimeSurvey permissions instead of File Browser |
| [Quality presets](quality-presets.md) | two presets per medium, one duration cap, derived size limits |
| [Protecting storage and data](storage-and-data-lifecycle.md) | disk pause, media check, discarded takes, orphans |
