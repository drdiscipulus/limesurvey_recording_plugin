// SPDX-License-Identifier: GPL-3.0-only

/*
 * Technical-check rules for MediaRecordingQuestion.
 *
 * A question configured as a technical check only accepts a take of the
 * minimum length with audible sound. Repeated or unrecoverable technical
 * failures become "proven"; only then may the respondent end the study, which
 * submits a TECHFAIL marker that the plugin turns into a screen-out.
 * Respondent choices such as denying microphone access never count, so the
 * screen-out cannot be used to skip the check.
 */
(function () {
  "use strict";

  // Failures needed before a code counts as proven. One is enough when the
  // device or browser can never succeed; transient problems need repeats.
  var FAILURE_THRESHOLDS = Object.freeze({
    NOT_SUPPORTED: 1,
    NO_DEVICE: 1,
    UPLOAD_REJECTED: 1,
    DEVICE_UNREADABLE: 2,
    DEVICE_TIMEOUT: 2,
    RECORDER_ERROR: 2,
    NO_DATA: 2,
    NO_SOUND: 2,
    UPLOAD_FAILED: 3,
  });

  var START_ERROR_CODES = Object.freeze({
    NotFoundError: "NO_DEVICE",
    NotReadableError: "DEVICE_UNREADABLE",
    DeviceReadyTimeout: "DEVICE_TIMEOUT",
    NotSupportedError: "RECORDER_ERROR",
  });

  var REJECTED_UPLOAD_CODES = ["INVALID_MEDIA", "UNSUPPORTED_MEDIA_TYPE"];

  function TechnicalCheck(config) {
    this.counts = {};
    this.provenFailure = "";
    this.configure(config);
  }

  /** Apply (refreshed) question settings without resetting failure counts. */
  TechnicalCheck.prototype.configure = function (config) {
    var settings = config && config.technicalCheck ? config.technicalCheck : {};
    this.enabled = Boolean(settings.enabled);
    this.minDurationSeconds = Math.max(1, parseInt(settings.minDurationSeconds, 10) || 3);
    this.minDurationMs = this.minDurationSeconds * 1000;
  };

  /** Count a failure; returns true once any failure is proven. */
  TechnicalCheck.prototype.recordFailure = function (code) {
    if (!this.enabled || !FAILURE_THRESHOLDS[code]) {
      return Boolean(this.provenFailure);
    }
    this.counts[code] = (this.counts[code] || 0) + 1;
    if (!this.provenFailure && this.counts[code] >= FAILURE_THRESHOLDS[code]) {
      this.provenFailure = code;
    }
    return Boolean(this.provenFailure);
  };

  /** Map a getUserMedia/recorder start error; permission denial maps to "". */
  TechnicalCheck.prototype.codeForStartError = function (error) {
    return error && START_ERROR_CODES[error.name] ? START_ERROR_CODES[error.name] : "";
  };

  TechnicalCheck.prototype.codeForUploadError = function (uploadErrorCode) {
    return REJECTED_UPLOAD_CODES.indexOf(uploadErrorCode) !== -1 ? "UPLOAD_REJECTED" : "UPLOAD_FAILED";
  };

  /**
   * Judge a finished take. Returns the translation key explaining why it
   * cannot be saved, or "" when it passes. An unmeasurable level passes:
   * the check must not fail respondents because measurement is unavailable.
   */
  TechnicalCheck.prototype.rejectionForTake = function (take) {
    if (!this.enabled) {
      return "";
    }
    if (take.silent) {
      return "check_no_sound";
    }
    return take.durationMs < this.minDurationMs ? "check_too_short" : "";
  };

  TechnicalCheck.prototype.failureMarker = function () {
    return this.provenFailure ? "TECHFAIL:" + this.provenFailure : "";
  };

  /**
   * Notice offering to end the study; onConfirmed runs after the respondent
   * confirms the browser dialog.
   */
  TechnicalCheck.createFailurePanel = function (translate, onConfirmed) {
    var panel = document.createElement("div");
    panel.className = "mrq__notice mrq__check-failure";
    panel.setAttribute("role", "alert");
    var text = document.createElement("p");
    text.textContent = translate("check_failure_text");
    var button = document.createElement("button");
    button.type = "button";
    button.className = "btn btn-outline-danger mrq__button mrq__button--end-study";
    button.textContent = translate("button_end_study");
    button.addEventListener("click", function () {
      if (window.confirm(translate("confirm_end_study"))) {
        onConfirmed();
      }
    });
    panel.appendChild(text);
    panel.appendChild(button);
    return panel;
  };

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.TechnicalCheck = TechnicalCheck;
})();
