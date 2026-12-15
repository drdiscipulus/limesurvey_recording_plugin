// SPDX-License-Identifier: GPL-3.0-only

/*
 * DOM adapter for MediaRecordingQuestion.
 *
 * The plugin renders one recorder shell per recording question,
 * owned through data-mrq-question-id, with the native LimeSurvey answer field
 * inside it. All LimeSurvey and shell selectors live in this module.
 */
(function () {
  "use strict";

  var SELECTORS = Object.freeze({
    root: "[data-mrq-root]",
    answerField: "[data-mrq-answer-field]",
    action: "[data-mrq-action]",
    status: "[data-mrq-status]",
    timer: "[data-mrq-timer]",
    preview: "[data-mrq-preview]",
    previewPlaceholder: "[data-mrq-preview-placeholder]",
    title: "[data-mrq-title]",
    instruction: ".mrq__instruction",
    actions: "[data-mrq-actions]",
    dangerActions: "[data-mrq-danger-actions]",
    audioPreview: "[data-mrq-audio-preview]",
    videoLive: "[data-mrq-video-live]",
    videoRecorded: "[data-mrq-video-recorded]",
    // LimeSurvey's question container (id="question<qid>").
    questionRoot: '[id^="question"], [data-question-id], [data-questionid]',
  });

  /**
   * Find the shell owned by exactly this question ID: either the shell says
   * so itself, or it sits in LimeSurvey's own container id="question<qid>".
   * The container is needed on LimeSurvey 7, whose theme variables do not
   * expose the question ID to the template. Exact IDs mean similar IDs or
   * question codes can never be confused.
   */
  function findShell(questionId) {
    if (!/^[0-9]+$/.test(questionId)) {
      return null;
    }
    return document.querySelector(SELECTORS.root + '[data-mrq-question-id="' + questionId + '"]') ||
      document.querySelector("#question" + questionId + " " + SELECTORS.root);
  }

  /**
   * Locate the shell, its LimeSurvey question container and answer field.
   * Survey-wide bootstrap data also lists questions on other pages; those
   * resolve to an empty context.
   */
  function resolveBindingContext(config) {
    var shell = findShell(config && config.questionId ? String(config.questionId) : "");

    if (!shell) {
      return { questionRoot: null, shellRoot: null, answerField: null };
    }
    return {
      questionRoot: shell.closest(SELECTORS.questionRoot) || shell,
      shellRoot: shell,
      answerField: shell.querySelector(SELECTORS.answerField),
    };
  }

  function setShellDataset(shell, config) {
    shell.setAttribute("data-mrq-variant", String(config.variant || ""));
    shell.setAttribute("data-mrq-question-id", String(config.questionId || ""));
    shell.setAttribute("data-mrq-survey-id", String(config.surveyId || ""));
    shell.setAttribute("data-mrq-question-code", String(config.questionCode || ""));
    shell.setAttribute("data-mrq-existing-file-ref", String(config.existingFileRef || ""));
    shell.setAttribute("data-mrq-required", config.required ? "1" : "0");
    shell.setAttribute("data-mrq-question-language", String(config.questionLanguage || "en"));
    if (config.upload && config.upload.responseSubject) {
      shell.setAttribute("data-mrq-response-subject", String(config.upload.responseSubject));
    }
  }

  /** Configuration rendered on the shell; the plugin bootstrap overrides it. */
  function extractConfig(shell) {
    return {
      questionId: shell.getAttribute("data-mrq-question-id"),
      surveyId: shell.getAttribute("data-mrq-survey-id"),
      questionCode: shell.getAttribute("data-mrq-question-code"),
      variant: shell.getAttribute("data-mrq-variant"),
      required: shell.getAttribute("data-mrq-required"),
      existingFileRef: shell.getAttribute("data-mrq-existing-file-ref"),
      responseSubject: shell.getAttribute("data-mrq-response-subject"),
      questionLanguage: shell.getAttribute("data-mrq-question-language"),
    };
  }

  function collectElements(shell, bindingContext) {
    return {
      fileRefInput: (bindingContext && bindingContext.answerField) || shell.querySelector(SELECTORS.answerField),
      status: shell.querySelector(SELECTORS.status),
      timer: shell.querySelector(SELECTORS.timer),
      preview: shell.querySelector(SELECTORS.preview),
      previewPlaceholder: shell.querySelector(SELECTORS.previewPlaceholder),
      title: shell.querySelector(SELECTORS.title),
      instruction: shell.querySelector(SELECTORS.instruction),
      actions: shell.querySelector(SELECTORS.actions),
      dangerActions: shell.querySelector(SELECTORS.dangerActions),
      audioPreview: shell.querySelector(SELECTORS.audioPreview),
      videoLive: shell.querySelector(SELECTORS.videoLive),
      videoRecorded: shell.querySelector(SELECTORS.videoRecorded),
    };
  }

  function collectButtons(shell) {
    var buttons = {};
    shell.querySelectorAll(SELECTORS.action).forEach(function (button) {
      buttons[button.getAttribute("data-mrq-action")] = button;
    });
    return buttons;
  }

  /**
   * Hidden notice box placed directly below the action buttons. Below, not
   * above: a notice that appears or disappears must not move the buttons
   * under the respondent's finger (issue #2).
   */
  function createNotice(shell, actions, className, role) {
    var notice = document.createElement("div");
    notice.className = "mrq__notice" + (className ? " " + className : "");
    notice.setAttribute("role", role);
    notice.hidden = true;
    if (actions) {
      actions.insertAdjacentElement("afterend", notice);
    } else {
      shell.appendChild(notice);
    }
    return notice;
  }

  /** Progress bar and time label shown below a recorded preview. */
  function createPlaybackBar(preview) {
    var playback = document.createElement("div");
    playback.className = "mrq__playback";
    playback.hidden = true;
    playback.innerHTML = '<progress class="mrq__progress" max="1" value="0"></progress>' +
      '<span class="mrq__playback-time" aria-live="off">00:00 / 00:00</span>';
    preview.appendChild(playback);
    return playback;
  }

  // LimeSurvey renders the mandatory error after a rejected submit and only
  // clears it on the next server round trip. A saved recording answers the
  // question, so hide that stale error and restore it if the answer is removed.
  function setNativeMandatoryResolved(shell, resolved) {
    var questionRoot = shell.closest(SELECTORS.questionRoot);
    if (!questionRoot) {
      return;
    }

    if (resolved && questionRoot.classList.contains("input-error")) {
      questionRoot.classList.remove("input-error");
      questionRoot.setAttribute("data-mrq-cleared-input-error", "1");
    } else if (!resolved && questionRoot.getAttribute("data-mrq-cleared-input-error") === "1") {
      questionRoot.classList.add("input-error");
      questionRoot.removeAttribute("data-mrq-cleared-input-error");
    }

    questionRoot.querySelectorAll(".question-valid-container .ls-question-mandatory").forEach(function (notice) {
      notice.hidden = resolved;
    });
  }

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.Dom = Object.freeze({
    SELECTORS: SELECTORS,
    resolveBindingContext: resolveBindingContext,
    setShellDataset: setShellDataset,
    extractConfig: extractConfig,
    collectElements: collectElements,
    collectButtons: collectButtons,
    createNotice: createNotice,
    createPlaybackBar: createPlaybackBar,
    setNativeMandatoryResolved: setNativeMandatoryResolved,
  });
})();
