// SPDX-License-Identifier: GPL-3.0-only

/*
 * Controller extension. Saving a take as the question's answer: upload (also
 * as a retry), replacement by a new take, cancelling a start, discarding a
 * take, deleting the saved recording, and the native LimeSurvey answer field
 * that carries the signed reference.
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
  var TouchSafety = shared.TouchSafety;
  var UploadService = shared.UploadService;
  var STATES = shared.ControllerSupport.STATES;
  var proto = shared.Controller.prototype;

  // ---------------------------------------------------------------------------
  // Upload and replace
  // ---------------------------------------------------------------------------

  // States from which Save uploads the take: the first time or as a retry.
  var UPLOADABLE_STATES = [STATES.STOPPED, STATES.PREVIEWING, STATES.UPLOAD_ERROR];

  /** Used by UploadService.upload(). */
  proto.getPreparedUploadPayload = function () {
    return this.preparedUpload;
  };

  proto.uploadRecording = async function () {
    if (UPLOADABLE_STATES.indexOf(this.state) === -1 || this.isSavedView()) {
      return;
    }
    if (!this.recordingBlob || !this.preparedUpload) {
      this.markUploadError(this.translate("upload_no_recording_available"));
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

  // ---------------------------------------------------------------------------
  // Cancel, discard and delete (the danger row)
  // ---------------------------------------------------------------------------

  // States with an unsaved take (or one being recorded) that Discard drops.
  var DISCARDABLE_STATES = [STATES.RECORDING, STATES.PAUSED, STATES.STOPPED, STATES.PREVIEWING, STATES.UPLOAD_ERROR];

  /** Stop device preparation or the countdown and return to Start. */
  proto.cancelPreparation = function () {
    if (!this.preparationController) {
      return;
    }
    this.preparationController.abort();
    this.preparationController = null;
    this.resetToReadyState({ preserveStoredReference: this.hasReplacementReference() });
  };

  proto.canDiscard = function () {
    return DISCARDABLE_STATES.indexOf(this.state) !== -1 && !this.isSavedView();
  };

  /** Drop the current take after confirmation; a saved answer it would replace stays. */
  proto.discardRecording = async function () {
    if (!this.canDiscard() || !(await this.confirmDestructive("confirm_discard", "button_discard"))) {
      return;
    }
    // The recorder may have moved on while the dialog was open.
    if (this.destroyed || !this.canDiscard()) {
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

  /** Delete the saved recording from the upload service after confirmation. */
  proto.deleteSavedRecording = async function () {
    var reference = this.getStoredFileReference();
    if (!reference || !this.isSavedView() || !(await this.confirmDestructive("confirm_delete", "button_delete"))) {
      return;
    }
    if (this.destroyed || !this.isSavedView() || this.getStoredFileReference() !== reference) {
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

  /**
   * In-page confirmation with a briefly disabled Yes and a focused Keep, so a
   * stray second tap cannot confirm (see media-recording-touch-safety.js).
   * Resolves false while another confirmation is open.
   */
  proto.confirmDestructive = async function (messageKey, confirmLabelKey) {
    if (this.confirmPending) {
      return false;
    }
    this.confirmPending = true;
    try {
      return await TouchSafety.confirmDestructive(this.root, {
        message: this.translate(messageKey),
        confirmLabel: this.translate(confirmLabelKey),
        keepLabel: this.translate("button_keep"),
      });
    } finally {
      this.confirmPending = false;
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
    // LimeSurvey re-evaluates conditions on the page ("show this question only
    // when REC1 is answered") for visible text inputs only, so tell it.
    if (typeof window.checkconditions === "function") {
      window.checkconditions(fileReference, field.name, "text", "keyup");
    }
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
