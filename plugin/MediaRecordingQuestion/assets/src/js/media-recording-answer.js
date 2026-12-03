// SPDX-License-Identifier: GPL-3.0-only

/*
 * Controller extension. Saving a take as the question's answer: upload, retry, replacement by a new
 * take, deletion, and the native LimeSurvey answer field that carries the
 * signed reference.
 * Adds methods to MediaRecordingQuestion.Controller (media-recording-question.js),
 * which must load first; AssetRegistry::FRONTEND_SCRIPTS lists the order.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  if (!shared.Controller || !shared.ControllerSupport) {
    throw new Error("media-recording-question.js must load before media-recording-answer.js.");
  }
  var Config = shared.Config;
  var StateRules = shared.StateRules;
  var UploadService = shared.UploadService;
  var STATES = shared.ControllerSupport.STATES;
  var proto = shared.Controller.prototype;

  // ---------------------------------------------------------------------------
  // Upload, replace, discard and delete
  // ---------------------------------------------------------------------------

  /** Used by UploadService.upload(). */
  proto.getPreparedUploadPayload = function () {
    return this.preparedUpload;
  };

  proto.uploadRecording = async function () {
    if (!this.recordingBlob || !this.preparedUpload) {
      this.markUploadError(this.translate("upload_no_recording_available"));
      return;
    }
    if (this.state === STATES.UPLOADING) {
      return;
    }

    this.uploadService.setEndpoint(this.config.upload.endpoint);
    this.transitionTo(STATES.UPLOADING, { statusKey: "status_uploading" });
    try {
      var response = await this.uploadService.upload(this);
      if (!this.destroyed) {
        this.markUploadSuccess(response.file_reference);
      }
    } catch (error) {
      if (this.destroyed) {
        return;
      }
      var failure = UploadService.describeError(error, this.translate.bind(this));
      this.markUploadError(failure.text, failure.retryable);
      if (failure.code) {
        this.reportTechnicalFailure(this.technicalCheck.codeForUploadError(failure.code));
      }
    }
  };

  proto.retryUpload = function () {
    if (this.state === STATES.UPLOAD_ERROR || (this.state === STATES.PREVIEWING && this.previousTerminalState === STATES.UPLOAD_ERROR)) {
      this.uploadRecording();
    }
  };

  proto.markUploadSuccess = function (fileReference) {
    if (!fileReference) {
      return;
    }
    if (this.hasReplacementReference()) {
      this.recovery.persistPendingReplacementRecovery(this.previousFileReferenceForReplacement, fileReference);
    } else {
      this.recovery.clearPendingReplacementRecovery();
    }
    this.setStoredFileReference(fileReference);
    this.lastUploadedFileReference = fileReference;
    this.previousFileReferenceForReplacement = "";
    this.recovery.persistFileReference(fileReference);
    this.recovery.clearDirtyAttemptMarker();
    this.transitionTo(STATES.UPLOAD_SUCCESS, {
      statusKey: this.technicalCheck.enabled ? "status_check_passed" : "status_upload_complete",
    });
  };

  /** A failed replacement keeps the previously saved answer. */
  proto.markUploadError = function (message, retryable) {
    this.uploadRetryable = retryable !== false;
    if (this.hasReplacementReference()) {
      this.setStoredFileReference(this.previousFileReferenceForReplacement);
      this.recovery.persistFileReference(this.previousFileReferenceForReplacement);
      this.recovery.clearDirtyAttemptMarker();
    } else {
      this.clearStoredFileReference();
      this.recovery.clearPersistedFileReference();
      this.recovery.setDirtyAttemptMarker();
    }
    this.transitionTo(STATES.UPLOAD_ERROR, { statusText: message || this.translate("status_upload_failed_retry") });
  };

  /** Start a new take that will replace the saved one once uploaded. */
  proto.reRecord = function () {
    var replaceable = StateRules.isTerminal(this.state) || this.state === STATES.PREVIEWING;
    if (!replaceable || (!this.config.allowReRecord && this.state === STATES.UPLOAD_SUCCESS)) {
      return;
    }
    this.previousFileReferenceForReplacement = this.elements.fileRefInput
      ? this.elements.fileRefInput.value
      : this.lastUploadedFileReference;
    this.resetToReadyState({ preserveStoredReference: this.hasReplacementReference() });
  };

  /** Cancel preparation, discard a local take, or delete the saved recording. */
  proto.deleteRecording = function () {
    if (this.preparationController) {
      this.preparationController.abort();
      this.preparationController = null;
      this.resetToReadyState({ preserveStoredReference: this.hasReplacementReference() });
      return;
    }
    if (this.isSavedView()) {
      this.deleteSavedRecording();
      return;
    }
    var discardable = [STATES.RECORDING, STATES.PAUSED, STATES.STOPPED, STATES.PREVIEWING, STATES.UPLOAD_ERROR];
    if (discardable.indexOf(this.state) === -1 || !window.confirm(this.translate("confirm_discard"))) {
      return;
    }
    if (this.hasReplacementReference()) {
      // Restore the saved answer but keep it as the base for the next Start.
      var previous = this.previousFileReferenceForReplacement;
      this.lastUploadedFileReference = previous;
      this.setStoredFileReference(previous);
      this.recovery.persistFileReference(previous);
      this.resetToReadyState({ preserveStoredReference: true });
      return;
    }
    this.resetToReadyState();
  };

  proto.deleteSavedRecording = async function () {
    var reference = this.getStoredFileReference();
    if (!reference || !window.confirm(this.translate("confirm_delete"))) {
      return;
    }
    this.transitionTo(STATES.DELETING, { statusKey: "status_deleting" });
    try {
      await this.uploadService.deleteRecording(this, reference);
      if (this.destroyed) {
        return;
      }
      this.recovery.markDeleted(reference);
      // A replacement may still be rendered with its original server answer
      // until native LimeSurvey navigation submits the new field value.
      if (this.config.existingFileRef) {
        this.recovery.markDeleted(this.config.existingFileRef);
      }
      this.config.existingFileRef = "";
      this.lastUploadedFileReference = "";
      this.previousFileReferenceForReplacement = "";
      this.resetToReadyState();
    } catch (error) {
      if (!this.destroyed) {
        this.transitionTo(STATES.UPLOAD_SUCCESS, { statusKey: "status_delete_failed" });
      }
    }
  };


  // ---------------------------------------------------------------------------
  // LimeSurvey answer field
  // ---------------------------------------------------------------------------

  proto.setStoredFileReference = function (fileReference) {
    var field = this.elements.fileRefInput;
    if (!field) {
      return;
    }
    field.value = fileReference;
    field.dispatchEvent(new Event("input", { bubbles: true }));
    field.dispatchEvent(new Event("change", { bubbles: true }));
  };

  proto.clearStoredFileReference = function () {
    this.setStoredFileReference("");
  };

  proto.getStoredFileReference = function () {
    return this.elements.fileRefInput
      ? String(this.elements.fileRefInput.value || "").trim()
      : this.config.existingFileRef || "";
  };

  proto.hasReplacementReference = function () {
    return Config.isValidFileReference(this.previousFileReferenceForReplacement);
  };
})();
