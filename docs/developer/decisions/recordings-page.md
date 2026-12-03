# Recordings Page Inside LimeSurvey

## Context

Researchers originally reached recordings through File Browser, a separate
web application with shared accounts that saw every survey and were not
linked to LimeSurvey users. The project behind it is archived.

## Decision

The plugin adds a Recordings page to each survey, rendered through
LimeSurvey's plugin helper and built like LimeSurvey's Responses page (filter
row, sortable columns, action menu, selection, LimeSurvey's footer and page
sizes). Every request checks LimeSurvey's own survey permission (`responses`
read for listing and downloading, delete for deleting). The plugin talks to
the upload service server to server with admin grants that are valid for 60
seconds, one survey and one action; the browser never sees them. Downloads
are streamed through LimeSurvey. File Browser was removed.

LimeSurvey 7.12's survey side menu is a fixed list, so the page is reached
from a button on the Responses page and from the Tools menu. The page header
(breadcrumb, "Back to responses") is adjusted in the browser, because the
survey top bar comes from LimeSurvey's core layout.

## Consequences

- Access follows LimeSurvey users, groups and survey permissions; there is no
  second login.
- The upload service has admin routes that must stay unreachable from the
  internet (refused when proxied, not routed by the proxy examples).
- Sorting and filtering by LimeSurvey response ID need LimeSurvey's data, so
  the page reads all active recordings of a survey (500 per request) and cuts
  the page itself.
