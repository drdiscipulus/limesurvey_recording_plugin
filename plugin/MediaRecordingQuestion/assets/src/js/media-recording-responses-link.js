// SPDX-License-Identifier: GPL-3.0-only

/*
 * Link from LimeSurvey's Responses page to the plugin's Recordings page.
 *
 * Researchers look for recordings next to the responses, and LimeSurvey has
 * no extension point there, so the link is placed at the top of the page.
 * The plugin passes href and texts in window.MediaRecordingQuestionRecordingsLink.
 */
(function (window, document) {
  "use strict";

  var link = window.MediaRecordingQuestionRecordingsLink;
  if (!link || document.getElementById("mrq-recordings-link")) {
    return;
  }

  var box = document.createElement("div");
  box.className = "alert alert-info d-flex align-items-center gap-3 mb-3";
  var text = document.createElement("span");
  text.textContent = link.text;
  var anchor = document.createElement("a");
  anchor.id = "mrq-recordings-link";
  anchor.className = "btn btn-primary btn-sm";
  anchor.href = link.href;
  anchor.textContent = link.label;
  box.appendChild(text);
  box.appendChild(anchor);

  var target = document.querySelector(".side-body") || document.querySelector("main") || document.body;
  target.insertBefore(box, target.firstChild);
})(window, document);
