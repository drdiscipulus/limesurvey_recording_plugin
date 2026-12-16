// SPDX-License-Identifier: GPL-3.0-only

(function () {
  "use strict";

  /*
   * Classic question editor: show the recording settings only where they
   * apply. LimeSurvey adds the plugin's question attributes to every Short
   * free text question, so an ordinary text question shows only "Record the
   * answer"; the other recording settings appear once it is set to audio or
   * video. The question types "Audio recording" / "Video recording" fix the
   * media themselves: they show all recording settings and hide "Record the
   * answer", so the two cannot disagree. Sections left empty are hidden, and
   * the recording section is moved right after the general settings.
   */
  var MARKER = "mrq_recording";
  var RECORDING_THEMES = ["mediarecording_audio", "mediarecording_video"];

  function isRecordingTheme() {
    var themeInput = document.getElementById("question_theme_name") || document.querySelector("[name='question[question_theme_name]']");
    return Boolean(themeInput) && RECORDING_THEMES.indexOf(themeInput.value) !== -1;
  }

  function attributeName(input) {
    var match = /\[(mrq_[a-z_]+)\]$/.exec(input.name || "");
    return match ? match[1] : "";
  }

  function settingInputs() {
    return Array.prototype.filter.call(document.querySelectorAll("[name^='advancedSettings[']"), function (input) {
      return attributeName(input) !== "";
    });
  }

  function block(input) {
    return input.closest(".question-option-general-setting-block") || input.closest(".mb-3") || input.parentNode;
  }

  function isShortText() {
    var typeInput = document.querySelector("[name='question[type]']");
    return Boolean(typeInput) && typeInput.value === "S";
  }

  function apply() {
    var inputs = settingInputs();
    if (!inputs.length || !isShortText()) {
      return;
    }
    var marker = inputs.filter(function (input) { return attributeName(input) === MARKER; })[0];
    var themed = isRecordingTheme();
    var recording = themed || (Boolean(marker) && marker.value !== "");
    inputs.forEach(function (input) {
      block(input).hidden = attributeName(input) === MARKER ? themed : !recording;
    });
    Array.prototype.forEach.call(document.querySelectorAll(".panel-advancedquestionsettings"), function (section) {
      if (section.querySelector("[name*='[mrq_']") === null) {
        return;
      }
      var blocks = section.querySelectorAll(".question-option-general-setting-block");
      section.hidden = Array.prototype.every.call(blocks, function (item) { return item.hidden; });
    });
    placeRecordingSection(marker);
  }

  function placeRecordingSection(marker) {
    var recording = marker ? marker.closest(".accordion-item") : null;
    var general = recording ? recording.parentNode.querySelector(".accordion-item") : null;
    if (!recording || !general || general === recording || general.nextElementSibling === recording) {
      return;
    }
    general.parentNode.insertBefore(recording, general.nextElementSibling);
  }

  // The settings panel arrives late and is rebuilt by the editor, so apply
  // now and again shortly after.
  function schedule() {
    window.setTimeout(apply, 0);
    window.setTimeout(apply, 250);
  }

  document.addEventListener("change", function (event) {
    if (event.target && attributeName(event.target) === MARKER) {
      apply();
    }
  });

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", schedule);
  } else {
    schedule();
  }
  if (window.jQuery) {
    window.jQuery(document).on("pjax:success pjax:scriptcomplete ajaxComplete", schedule);
  }
  if (window.MutationObserver) {
    // The editor reloads the settings panel when the question type changes.
    new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true });
  }

  window.MediaRecordingQuestionAdmin = { apply: apply };
})();
