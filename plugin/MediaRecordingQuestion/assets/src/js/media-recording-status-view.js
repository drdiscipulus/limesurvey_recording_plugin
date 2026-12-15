// SPDX-License-Identifier: GPL-3.0-only

/*
 * Controller extension. Texts the respondent sees: translated labels and status line, notices, the
 * sound warning and the technical-check failure panel.
 * Adds methods to MediaRecordingQuestion.Controller (media-recording-question.js),
 * which must load first; AssetRegistry::FRONTEND_SCRIPTS lists the order.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  if (!shared.Controller || !shared.ControllerSupport) {
    throw new Error("media-recording-question.js must load before media-recording-status-view.js.");
  }
  var Dom = shared.Dom;
  var I18n = shared.I18n;
  var TechnicalCheck = shared.TechnicalCheck;
  var STATES = shared.ControllerSupport.STATES;
  var BUTTON_LABELS = shared.ControllerSupport.BUTTON_LABELS;
  var proto = shared.Controller.prototype;

  // ---------------------------------------------------------------------------
  // Language and status
  // ---------------------------------------------------------------------------

  proto.translate = function (key, vars) {
    return I18n.translate(this.currentLanguage, key, vars);
  };

  proto.applyLanguage = function (language) {
    var isVideo = this.config.variant === "videorecording";
    this.currentLanguage = I18n.normalizeLanguage(language);
    this.root.setAttribute("lang", this.currentLanguage);
    this.root.setAttribute("data-mrq-language", this.currentLanguage);

    this.setTranslatedText(this.elements.instruction, isVideo ? "instruction_video" : "instruction_audio");
    this.setTranslatedText(this.elements.title, isVideo ? "recorder_title_video" : "recorder_title_audio");
    if (this.elements.actions) {
      this.elements.actions.setAttribute("aria-label", this.translate(isVideo ? "controls_video_aria" : "controls_audio_aria"));
    }
    this.updateButtonLabels();
    if (!this.recordingBlob) {
      this.setTranslatedText(this.elements.previewPlaceholder, this.mode.previewPlaceholderKey);
    }
    if (this.lastStatusTranslation) {
      this.setStatusTranslation(this.lastStatusTranslation.key, this.lastStatusTranslation.vars);
    }
  };

  proto.setTranslatedText = function (element, key) {
    if (element) {
      element.textContent = this.translate(key);
    }
  };

  /** Labels that depend on the state: Preview/Pause and Cancel/Discard/Delete. */
  proto.updateButtonLabels = function () {
    var self = this;
    Object.keys(BUTTON_LABELS).forEach(function (action) {
      self.setTranslatedText(self.buttons[action], BUTTON_LABELS[action]);
    });
    this.setTranslatedText(
      this.buttons["play-preview"], this.state === STATES.PREVIEWING ? "button_pause" : "button_play_preview"
    );
    this.setTranslatedText(
      this.buttons.delete,
      this.preparationController ? "button_cancel" : (this.isSavedView() ? "button_delete" : "button_discard")
    );
  };

  proto.setStatusText = function (message) {
    this.root.removeAttribute("data-mrq-saved");
    this.lastStatusTranslation = null;
    if (this.elements.status) {
      this.elements.status.textContent = message;
    }
  };

  proto.setStatusTranslation = function (key, vars) {
    var saved = key === "status_upload_complete" || key === "status_check_passed";
    this.root.setAttribute("data-mrq-saved", saved ? "1" : "0");
    this.lastStatusTranslation = { key: key, vars: vars || {} };
    if (this.elements.status) {
      this.elements.status.textContent = this.translate(key, vars);
    }
  };


  // ---------------------------------------------------------------------------
  // Notices and technical check
  // ---------------------------------------------------------------------------

  proto.showNotice = function (message) {
    if (!this.submissionNotice) {
      this.submissionNotice = Dom.createNotice(this.root, this.elements.actions, "", "alert");
    }
    this.submissionNotice.textContent = message;
    this.submissionNotice.hidden = false;
  };

  proto.hideNotice = function () {
    if (this.submissionNotice) {
      this.submissionNotice.hidden = true;
      this.submissionNotice.textContent = "";
    }
  };

  proto.setSoundWarning = function (key) {
    if (!key) {
      if (this.soundWarning) {
        this.soundWarning.hidden = true;
      }
      return;
    }
    if (!this.soundWarning) {
      this.soundWarning = Dom.createNotice(this.root, this.elements.actions, "mrq__notice--sound", "status");
    }
    var seconds = key === "take_too_short" ? this.config.constraints.minDurationSeconds : this.technicalCheck.minDurationSeconds;
    this.soundWarning.textContent = this.translate(key, { seconds: seconds });
    this.soundWarning.hidden = false;
  };

  /**
   * Explain a take that cannot be (or should not be) saved. A silent take on
   * an ordinary question is only a warning: measurement is never certain.
   * While recording, the level meter drives the live hint instead.
   */
  proto.updateSoundWarning = function () {
    if (this.state === STATES.RECORDING) {
      return;
    }
    var reviewing = this.state === STATES.STOPPED || this.state === STATES.PREVIEWING || this.state === STATES.UPLOAD_ERROR;
    var key = this.checkRejectionKey || (this.recordingSilent ? "warning_no_sound" : "");
    this.setSoundWarning(reviewing ? key : "");
  };

  /** Offer ending the study once a technical-check failure is proven. */
  proto.reportTechnicalFailure = function (code) {
    if (!code || !this.technicalCheck.recordFailure(code) || this.technicalFailurePanel) {
      return;
    }
    this.technicalFailurePanel = TechnicalCheck.createFailurePanel(
      this.translate.bind(this), this.submitTechnicalFailure.bind(this)
    );
    this.root.appendChild(this.technicalFailurePanel);
  };

  /** Submit the TECHFAIL marker through LimeSurvey's own Next button. */
  proto.submitTechnicalFailure = function () {
    var form = this.root.closest("form");
    this.screenOutRequested = true;
    this.releaseMediaStream();
    this.setStoredFileReference(this.technicalCheck.failureMarker());
    var next = form && form.querySelector('#ls-button-submit, button[name="move"][value="movenext"], button[name="move"][value="movesubmit"]');
    if (next) {
      next.click();
    } else if (form) {
      form.requestSubmit();
    }
  };
})();
