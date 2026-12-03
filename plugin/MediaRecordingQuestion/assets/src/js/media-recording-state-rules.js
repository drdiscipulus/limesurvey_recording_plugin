// SPDX-License-Identifier: GPL-3.0-only

/*
 * Recorder states and the pure rules derived from them: visible actions,
 * answer validity and submit protection. No DOM access; the controller
 * passes a snapshot of its state.
 */
(function () {
  "use strict";

  var STATES = Object.freeze({
    IDLE: "idle",
    REQUESTING_PERMISSION: "requesting_permission",
    PREPARING: "preparing",
    COUNTDOWN: "countdown",
    READY: "ready",
    RECORDING: "recording",
    PAUSED: "paused",
    STOPPED: "stopped",
    PREVIEWING: "previewing",
    UPLOADING: "uploading",
    DELETING: "deleting",
    UPLOAD_SUCCESS: "upload_success",
    UPLOAD_ERROR: "upload_error",
  });

  // Every action button, in visual and keyboard order.
  var ACTIONS = Object.freeze(["start", "pause", "resume", "stop", "play-preview", "rerecord", "delete", "upload", "retry-upload"]);

  // Candidate actions per state; buttonStates() narrows them further.
  var STATE_ACTIONS = Object.freeze({
    idle: ["start"],
    requesting_permission: ["delete"],
    preparing: ["delete"],
    countdown: ["delete"],
    ready: ["start"],
    recording: ["pause", "stop", "delete"],
    paused: ["resume", "stop", "delete"],
    stopped: ["play-preview", "delete", "upload"],
    previewing: ["play-preview", "delete", "upload", "retry-upload"],
    uploading: [],
    deleting: [],
    upload_success: ["play-preview", "rerecord", "delete"],
    upload_error: ["play-preview", "delete", "retry-upload"],
  });

  // States in which a recording attempt or operation is unfinished.
  var BUSY_STATES = [STATES.REQUESTING_PERMISSION, STATES.RECORDING, STATES.PAUSED, STATES.STOPPED, STATES.UPLOADING];

  var SUBMIT_BLOCK_MESSAGES = Object.freeze({
    preparing: "status_start_wait",
    countdown: "status_start_wait",
    requesting_permission: "validation_requesting_permission",
    recording: "validation_recording",
    paused: "validation_paused",
    stopped: "validation_stopped",
    deleting: "status_deleting",
    uploading: "validation_uploading",
    upload_error: "validation_upload_error",
  });

  function isTerminal(state) {
    return state === STATES.STOPPED || state === STATES.UPLOAD_SUCCESS || state === STATES.UPLOAD_ERROR;
  }

  /** Previewing returns to the terminal state it started from. */
  function isPreviewOf(snapshot, terminalState) {
    return snapshot.state === STATES.PREVIEWING && snapshot.previousTerminalState === terminalState;
  }

  function isSavedView(snapshot) {
    return snapshot.state === STATES.UPLOAD_SUCCESS || isPreviewOf(snapshot, STATES.UPLOAD_SUCCESS);
  }

  /**
   * @param {{state: string, previousTerminalState: string, storedReferenceValid: boolean,
   *   storedReferenceValue: string, hasLocalRecording: boolean, hasDirtyAttempt: boolean,
   *   required: boolean}} snapshot
   */
  function isQuestionValid(snapshot) {
    var state = snapshot.state;
    if (state === STATES.DELETING || state === STATES.PREPARING || state === STATES.COUNTDOWN) {
      return false;
    }
    if (snapshot.storedReferenceValid) {
      return BUSY_STATES.indexOf(state) === -1 && !isPreviewOf(snapshot, STATES.STOPPED);
    }
    if (snapshot.storedReferenceValue) {
      return false;
    }
    if (BUSY_STATES.indexOf(state) !== -1 || state === STATES.UPLOAD_ERROR || state === STATES.PREVIEWING) {
      return false;
    }
    if (snapshot.hasLocalRecording || snapshot.hasDirtyAttempt) {
      return false;
    }
    return !snapshot.required;
  }

  /**
   * Empty idle answers belong to LimeSurvey's native mandatory validation;
   * only unfinished recordings or operations block the submit.
   */
  function blocksSubmission(snapshot) {
    var idle = snapshot.state === STATES.READY || snapshot.state === STATES.IDLE;
    if (idle && !snapshot.storedReferenceValue && !snapshot.hasLocalRecording && !snapshot.hasDirtyAttempt) {
      return false;
    }
    return !isQuestionValid(snapshot);
  }

  function submitBlockMessageKey(snapshot) {
    if (snapshot.state === STATES.PREVIEWING) {
      return snapshot.previousTerminalState === STATES.UPLOAD_ERROR ? "validation_upload_error" : "validation_previewing";
    }
    return SUBMIT_BLOCK_MESSAGES[snapshot.state] || "validation_incomplete";
  }

  /**
   * Visibility and enabled state of every action.
   *
   * @param {{state: string, previousTerminalState: string, hasLocalRecording: boolean,
   *   allowReRecord: boolean, isSupported: boolean, uploadRetryable: boolean,
   *   checkRejected: boolean}} snapshot
   * @return {Object<string, {visible: boolean, enabled: boolean}>}
   */
  function buttonStates(snapshot) {
    var candidates = STATE_ACTIONS[snapshot.state] || [];
    var result = {};

    ACTIONS.forEach(function (action) {
      var visible = candidates.indexOf(action) !== -1;

      if (action === "rerecord") {
        // Replace is also offered while previewing a saved recording.
        visible = snapshot.allowReRecord && (visible || isPreviewOf(snapshot, STATES.UPLOAD_SUCCESS));
      } else if (action === "play-preview") {
        visible = visible && snapshot.hasLocalRecording;
      } else if (action === "upload") {
        // A technical check never saves a silent or too-short take.
        visible = visible && snapshot.hasLocalRecording && !snapshot.checkRejected &&
          (snapshot.state === STATES.STOPPED || isPreviewOf(snapshot, STATES.STOPPED));
      } else if (action === "retry-upload") {
        visible = visible && snapshot.hasLocalRecording && snapshot.uploadRetryable &&
          (snapshot.state === STATES.UPLOAD_ERROR || isPreviewOf(snapshot, STATES.UPLOAD_ERROR));
      }

      result[action] = {
        visible: visible,
        enabled: visible && !(action === "start" && !snapshot.isSupported),
      };
    });

    return result;
  }

  /** Status shown when preview playback ends and the recorder returns to review. */
  function previewReturnStatusKey(terminalState) {
    if (terminalState === STATES.UPLOAD_SUCCESS) {
      return "status_upload_complete";
    }
    return terminalState === STATES.UPLOAD_ERROR ? "status_upload_failed_retry" : "status_recording_ready";
  }

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.StateRules = Object.freeze({
    STATES: STATES,
    ACTIONS: ACTIONS,
    isTerminal: isTerminal,
    isSavedView: isSavedView,
    isQuestionValid: isQuestionValid,
    blocksSubmission: blocksSubmission,
    submitBlockMessageKey: submitBlockMessageKey,
    buttonStates: buttonStates,
    previewReturnStatusKey: previewReturnStatusKey,
  });
})();
