// SPDX-License-Identifier: GPL-3.0-only

/*
 * Per-question recorder controller.
 *
 * Drives one rendered shell through the recording lifecycle (devices,
 * countdown, recording, review, preview, upload, replace, delete) and keeps
 * LimeSurvey's native answer field in sync.
 *
 * This file holds the constructor, set-up, the state machine and teardown.
 * The other parts of the controller add methods to the same prototype, each
 * in its own file:
 * - media-recording-status-view.js: texts, status line, notices, sound warning
 * - media-recording-capture.js: devices, MediaRecorder, timer
 * - media-recording-review.js: preview playback of a take
 * - media-recording-answer.js: upload, replace, delete, the answer field
 *
 * Collaborators:
 * - StateRules: states, visible actions, validity (pure rules)
 * - Dom: shell elements and LimeSurvey markup
 * - Recorder / LevelMeter: MediaRecorder setup and microphone level
 * - UploadService: upload transport and error descriptions
 * - RecoveryStore: same-tab recovery of saved references
 * - TechnicalCheck: rules of technical-check questions
 * - TouchSafety: arming of new buttons, in-page confirmation (issue #2)
 * The bootstrap module creates controllers and guards the survey form.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  var Config = shared.Config;
  var Dom = shared.Dom;
  var I18n = shared.I18n;
  var LevelMeter = shared.LevelMeter;
  var Recorder = shared.Recorder;
  var StateRules = shared.StateRules;
  var TechnicalCheck = shared.TechnicalCheck;
  var TouchSafety = shared.TouchSafety;
  var UploadService = shared.UploadService;

  if (!Config || !Dom || !I18n || !LevelMeter || !Recorder || !StateRules || !TechnicalCheck || !TouchSafety || !UploadService) {
    throw new Error("MediaRecordingQuestion modules must load before the controller.");
  }

  var STATES = StateRules.STATES;
  var STATE_CLASS_PREFIX = "mrq--state-";

  var START_ERROR_STATUS = Object.freeze({
    DeviceReadyTimeout: "status_start_failed",
    NotFoundError: "status_no_device_available",
    NotReadableError: "status_device_in_use",
    NotSupportedError: "status_recording_failed_retry",
  });

  var ACTION_METHODS = Object.freeze({
    start: "start",
    pause: "pause",
    resume: "resume",
    stop: "stop",
    upload: "uploadRecording",
    "play-preview": "playPreview",
    rerecord: "reRecord",
    cancel: "cancelPreparation",
    discard: "discardRecording",
    delete: "deleteSavedRecording",
  });

  // Fixed labels; only Preview turns into Pause during playback.
  var BUTTON_LABELS = Object.freeze({
    start: "button_start",
    pause: "button_pause",
    resume: "button_resume",
    stop: "button_stop",
    upload: "button_upload",
    "play-preview": "button_play_preview",
    rerecord: "button_rerecord",
    cancel: "button_cancel",
    discard: "button_discard",
    delete: "button_delete",
  });

  var PREVIEW_EVENTS = ["timeupdate", "loadedmetadata", "durationchange", "ended"];

  function debugLog(level, config, message, details) {
    if (!window.console || typeof window.console[level] !== "function") {
      return;
    }
    var prefix = "[MediaRecordingQuestion]" + (config && config.questionId ? " [Q" + config.questionId + "]" : "");
    if (details === undefined) {
      window.console[level](prefix + " " + message);
    } else {
      window.console[level](prefix + " " + message, details);
    }
  }

  function formatDuration(ms) {
    var totalSeconds = Math.max(0, Math.floor(ms / 1000));
    return String(Math.floor(totalSeconds / 60)).padStart(2, "0") + ":" + String(totalSeconds % 60).padStart(2, "0");
  }

  function generateAttemptId() {
    if (window.crypto && typeof window.crypto.randomUUID === "function") {
      return window.crypto.randomUUID();
    }
    return "mrq-" + Date.now() + "-" + Math.random().toString(16).slice(2);
  }

  function stopTracks(stream) {
    stream.getTracks().forEach(function (track) { track.stop(); });
  }

  function MediaRecordingController(root, config, bindingContext) {
    var binding = bindingContext || {};
    this.root = root;
    this.binding = binding;
    this.questionRoot = binding.questionRoot || root;
    this.config = config;
    this.mode = Recorder.selectMode(config);
    this.recovery = new window.MediaRecordingRecoveryStore(
      function () { return this.config; }.bind(this), Config.isValidFileReference
    );
    this.technicalCheck = new TechnicalCheck(config);
    this.uploadService = new UploadService({ endpoint: config.upload.endpoint });
    this.isSupported = Boolean(
      navigator.mediaDevices && typeof navigator.mediaDevices.getUserMedia === "function" && window.MediaRecorder
    );
    this.hasAnswerFieldBinding = Boolean(binding.answerField);
    this.elements = Dom.collectElements(root, binding);
    this.buttons = Dom.collectButtons(root);
    this.arming = new TouchSafety.ButtonArming();
    this.currentLanguage = I18n.normalizeLanguage(config.questionLanguage || "en");
    this.levelMeter = new LevelMeter({
      root: root,
      status: this.elements.status,
      actions: this.elements.actions,
      translate: this.translate.bind(this),
      onLiveSilence: this.handleLiveSilence.bind(this),
    });

    this.state = STATES.IDLE;
    this.previousTerminalState = STATES.STOPPED;
    this.destroyed = false;
    // Device and recorder resources of the current attempt.
    this.preparationController = null;
    this.mediaStream = null;
    this.mediaRecorder = null;
    this.activeMimeType = "";
    this.recordedChunks = [];
    this.ignoreRecorderStop = false;
    this.maxDurationStopRequested = false;
    // The finished take under review.
    this.recordingBlob = null;
    this.recordingObjectUrl = null;
    this.preparedUpload = null;
    this.recordingSilent = false;
    this.checkRejectionKey = "";
    this.uploadRetryable = true;
    this.previewAttempt = 0;
    // Timer.
    this.timerHandle = null;
    this.recordingStartedAt = null;
    this.accumulatedDurationMs = 0;
    // Answer references.
    this.lastUploadedFileReference = config.existingFileRef || "";
    this.previousFileReferenceForReplacement = "";
    this.screenOutRequested = false;
    // UI.
    this.lastStatusTranslation = null;
    this.playback = null;
    this.submissionNotice = null;
    this.soundWarning = null;
    this.technicalFailurePanel = null;
    // An open Discard or Delete confirmation; blocks a second one.
    this.confirmPending = false;

    this.handleActionClick = this.handleActionClick.bind(this);
    this.handlePreviewEnded = this.handlePreviewEnded.bind(this);
    this.handlePreviewError = this.handlePreviewError.bind(this);
    this.updatePlaybackProgress = this.updatePlaybackProgress.bind(this);
    this.handlePageHide = this.handlePageHide.bind(this);
    this.handleDataAvailableBound = this.handleDataAvailable.bind(this);
    this.handleRecorderStopBound = this.handleRecorderStop.bind(this);
    this.handleRecorderErrorBound = this.handleRecorderError.bind(this);

    this.initialize();
  }

  var proto = MediaRecordingController.prototype;

  // ---------------------------------------------------------------------------
  // Setup
  // ---------------------------------------------------------------------------

  proto.initialize = function () {
    this.setupShell();
    this.bindEvents();
    this.applyLanguage(this.currentLanguage);

    if (!this.isSupported) {
      debugLog("warn", this.config, "Recording support is not available in this browser.");
      this.root.classList.add("mrq--unsupported");
      this.revealPrompt();
      this.transitionTo(STATES.READY, { statusKey: "status_not_supported" });
      this.reportTechnicalFailure("NOT_SUPPORTED");
      return;
    }
    if (!this.hasAnswerFieldBinding) {
      debugLog("warn", this.config, "Could not bind to the LimeSurvey answer field.", { shellRoot: this.root });
      this.root.classList.add("mrq--binding-error");
      this.revealPrompt();
      this.transitionTo(STATES.READY, { statusKey: "status_binding_error" });
      this.setAllButtonsDisabled();
      return;
    }
    this.restoreSavedAnswer();
  };

  proto.setupShell = function () {
    Dom.setShellDataset(this.root, this.config);
    this.root.classList.add("mrq--js");
    if (this.elements.preview) {
      this.playback = Dom.createPlaybackBar(this.elements.preview);
      this.updatePlaybackProgress();
    }
    this.applyDisplayOptions();
  };

  proto.applyDisplayOptions = function () {
    if (this.elements.status) {
      this.elements.status.hidden = !this.config.showStatus;
    }
    this.updateTimerVisibility();
  };

  proto.bindEvents = function () {
    var self = this;
    window.addEventListener("pagehide", this.handlePageHide);
    Object.keys(this.buttons).forEach(function (action) {
      self.buttons[action].addEventListener("click", self.handleActionClick);
    });

    var media = this.mode.previewElement(this.elements);
    if (media) {
      media.controls = false;
      media.addEventListener("ended", this.handlePreviewEnded);
      media.addEventListener("pause", this.handlePreviewEnded);
      media.addEventListener("error", this.handlePreviewError);
      PREVIEW_EVENTS.forEach(function (eventName) {
        media.addEventListener(eventName, self.updatePlaybackProgress);
      });
    }
  };

  /**
   * Show a saved answer, re-apply a pending same-tab replacement, or report
   * an unfinished previous attempt. The server-rendered answer is
   * authoritative; recovery only fills in what LimeSurvey has not yet stored.
   */
  proto.restoreSavedAnswer = function () {
    var recovery = this.recovery;
    var rendered = this.getStoredFileReference();
    if (recovery.wasDeleted(rendered)) {
      this.config.existingFileRef = "";
      this.clearStoredFileReference();
      rendered = "";
    }
    var persisted = recovery.getPersistedFileReference();
    if (recovery.wasDeleted(persisted)) {
      recovery.clearPersistedFileReference();
      persisted = "";
    }

    var pending = recovery.getPendingReplacementRecovery();
    if (pending && !recovery.wasDeleted(pending.newFileReference) && rendered === pending.baseFileReference) {
      // LimeSurvey has not processed the page containing the replacement yet.
      // Restore only against the exact server-rendered base so a recording is
      // never applied to a different response or a later server value.
      this.setStoredFileReference(pending.newFileReference);
      this.showRestoredAnswer(pending.newFileReference);
      return;
    }
    if (pending) {
      recovery.clearPendingReplacementRecovery();
    }

    if (Config.isValidFileReference(rendered)) {
      this.showRestoredAnswer(rendered);
    } else if (Config.isValidFileReference(persisted) && !recovery.hasDirtyAttemptMarker()) {
      this.setStoredFileReference(persisted);
      this.lastUploadedFileReference = persisted;
      this.transitionTo(STATES.UPLOAD_SUCCESS, { statusKey: "status_upload_complete" });
    } else if (rendered !== "") {
      this.transitionTo(STATES.UPLOAD_ERROR, { statusKey: "status_invalid_stored_reference" });
    } else if (recovery.hasDirtyAttemptMarker()) {
      this.transitionTo(STATES.UPLOAD_ERROR, { statusKey: "status_previous_upload_incomplete" });
    } else {
      this.transitionTo(STATES.READY, { statusKey: "status_ready" });
    }
  };

  proto.showRestoredAnswer = function (reference) {
    this.lastUploadedFileReference = reference;
    this.recovery.persistFileReference(reference);
    this.recovery.clearDirtyAttemptMarker();
    this.transitionTo(STATES.UPLOAD_SUCCESS, { statusKey: "status_upload_complete" });
  };

  /** Apply a repeated bootstrap for the same shell. */
  proto.refreshConfig = function (nextConfig) {
    this.config = Config.merge(Dom.extractConfig(this.root), nextConfig || this.config || {});
    Dom.setShellDataset(this.root, this.config);
    this.technicalCheck.configure(this.config);
    this.uploadService.setEndpoint(this.config.upload.endpoint);
    this.applyDisplayOptions();
    this.applyLanguage(this.currentLanguage);
    this.transitionTo(this.state);
  };

  // ---------------------------------------------------------------------------
  // State
  // ---------------------------------------------------------------------------

  proto.snapshot = function () {
    var stored = this.getStoredFileReference();
    return {
      state: this.state,
      previousTerminalState: this.previousTerminalState,
      storedReferenceValue: stored,
      storedReferenceValid: Config.isValidFileReference(stored),
      hasLocalRecording: Boolean(this.recordingBlob),
      hasDirtyAttempt: this.recovery.hasDirtyAttemptMarker(),
      required: this.config.required,
      allowReRecord: this.config.allowReRecord,
      isSupported: this.isSupported,
      uploadRetryable: this.uploadRetryable,
      checkRejected: Boolean(this.checkRejectionKey),
    };
  };

  proto.isSavedView = function () {
    return StateRules.isSavedView(this.snapshot());
  };

  proto.isQuestionValid = function () {
    return StateRules.isQuestionValid(this.snapshot());
  };

  /** Used by the bootstrap form guard. */
  proto.blocksFormSubmission = function () {
    return !this.screenOutRequested && StateRules.blocksSubmission(this.snapshot());
  };

  proto.showSubmitBlockedNotice = function () {
    this.showNotice(this.translate(StateRules.submitBlockMessageKey(this.snapshot())));
  };

  proto.transitionTo = function (nextState, options) {
    if (this.destroyed) {
      return;
    }
    options = options || {};
    if (nextState !== STATES.PREVIEWING) {
      // Invalidate pending play() results of an earlier preview.
      this.previewAttempt += 1;
    }
    this.hideNotice();
    var previousState = this.state;
    this.state = nextState;
    if (StateRules.isTerminal(nextState)) {
      this.previousTerminalState = nextState;
    }

    this.root.setAttribute("data-mrq-state", nextState);
    this.root.setAttribute("data-mrq-valid", this.isQuestionValid() ? "1" : "0");
    this.updateRootStateClass(nextState);
    this.announceState(previousState, nextState);
    this.updatePromptVisibility(nextState);
    Dom.setNativeMandatoryResolved(this.root, Boolean(this.getStoredFileReference()));
    this.updateSoundWarning();
    this.applyButtonState();
    this.updateTimerVisibility();

    if (options.statusKey) {
      this.setStatusTranslation(options.statusKey, options.statusVars || { elapsed: this.getFormattedElapsed() });
    } else if (options.statusText) {
      this.setStatusText(options.statusText);
    }
    if (nextState !== STATES.PREVIEWING) {
      this.mode.pausePreview(this.elements);
    }
    if (nextState === STATES.READY || nextState === STATES.IDLE) {
      this.mode.clearLivePreview(this.elements);
    }
  };

  // States before the first take has started: a prompt marked with
  // class "mrq-prompt" stays hidden in them.
  var PROMPT_HIDDEN_STATES = [STATES.IDLE, STATES.READY, STATES.REQUESTING_PERMISSION, STATES.PREPARING, STATES.COUNTDOWN];

  /*
   * Elements with class "mrq-prompt" in the question text are hidden by CSS
   * until the first recording starts, so respondents meet the task while
   * recording and cannot prepare an answer (or have it prepared) beforehand.
   * Once shown it stays shown: for re-recordings, after a reload with a saved
   * answer and when the browser cannot record at all.
   */
  proto.updatePromptVisibility = function (state) {
    if (!this.promptShown && PROMPT_HIDDEN_STATES.indexOf(state) === -1) {
      this.revealPrompt();
    }
  };

  proto.revealPrompt = function () {
    this.promptShown = true;
    this.questionRoot.classList.add("mrq-prompt-open");
  };

  /*
   * Announces every state change as a bubbling "mrq:state" DOM event, so other
   * scripts on the survey page (for example an interaction logger) can record
   * the recording timeline without depending on the controller's internals.
   * The detail carries no media, file references or participant data.
   */
  proto.announceState = function (previousState, state) {
    // Repeated transitions into the same state (countdown ticks) are not news.
    if (previousState === state || typeof window.CustomEvent !== "function") {
      return;
    }
    var config = this.config || {};
    this.root.dispatchEvent(new window.CustomEvent("mrq:state", {
      bubbles: true,
      detail: {
        questionId: String(config.questionId || ""),
        questionCode: String(config.questionCode || ""),
        media: config.variant === "videorecording" ? "video" : "audio",
        state: state,
        previousState: previousState || "",
        durationMs: Math.round(this.getElapsedDurationMs() || 0),
      },
    }));
  };

  proto.updateRootStateClass = function (state) {
    var classList = this.root.classList;
    Object.keys(STATES).forEach(function (key) {
      classList.remove(STATE_CLASS_PREFIX + STATES[key].replace(/_/g, "-"));
    });
    classList.add(STATE_CLASS_PREFIX + state.replace(/_/g, "-"));
  };

  proto.applyButtonState = function () {
    var buttonStates = StateRules.buttonStates(this.snapshot());
    var buttons = this.buttons;
    var arming = this.arming;
    this.updateButtonLabels();
    Object.keys(buttons).forEach(function (action) {
      var buttonState = buttonStates[action] || { visible: false, enabled: false };
      buttons[action].hidden = !buttonState.visible;
      buttons[action].disabled = !buttonState.enabled;
      arming.observe(action, buttons[action]);
    });
    this.updateDangerRowVisibility();
  };

  /**
   * The danger row (divider plus Cancel, Discard or Delete) is shown only
   * when it holds a button. The primary row keeps its height even when
   * empty (CSS), so the danger row never moves up into it.
   */
  proto.updateDangerRowVisibility = function () {
    var row = this.elements.dangerActions;
    if (!row) {
      return;
    }
    var buttons = this.buttons;
    row.hidden = !StateRules.DESTRUCTIVE_ACTIONS.some(function (action) {
      return buttons[action] && !buttons[action].hidden;
    });
  };

  proto.setVisibleButtonsDisabled = function () {
    var buttons = this.buttons;
    Object.keys(buttons).forEach(function (action) {
      if (!buttons[action].hidden) {
        buttons[action].disabled = true;
      }
    });
  };

  proto.setAllButtonsDisabled = function () {
    var buttons = this.buttons;
    Object.keys(buttons).forEach(function (action) {
      buttons[action].disabled = true;
    });
  };

  // ---------------------------------------------------------------------------
  // Cleanup and teardown
  // ---------------------------------------------------------------------------

  proto.clearRecordingArtifacts = function (options) {
    options = options || {};
    this.mode.pausePreview(this.elements);
    this.mode.clearRecordedPreview(this.elements);
    this.mode.clearLivePreview(this.elements);
    this.revokeRecordingObjectUrl();
    this.recordingBlob = null;
    this.preparedUpload = null;
    this.recordedChunks = [];
    this.recordingSilent = false;
    this.checkRejectionKey = "";
    this.updatePlaybackProgress();

    if (this.elements.previewPlaceholder) {
      this.elements.previewPlaceholder.hidden = false;
      this.setTranslatedText(this.elements.previewPlaceholder, this.mode.previewPlaceholderKey);
    }
    if (!options.preserveStoredReference) {
      this.clearStoredFileReference();
      this.recovery.clearPersistedFileReference();
      this.recovery.clearPendingReplacementRecovery();
    }
  };

  proto.resetToReadyState = function (options) {
    this.stopTimer();
    this.discardActiveRecorder();
    this.releaseMediaStream();
    this.clearRecordingArtifacts(options);
    this.recovery.clearDirtyAttemptMarker();
    this.accumulatedDurationMs = 0;
    this.recordingStartedAt = null;
    this.maxDurationStopRequested = false;
    if (this.elements.timer) {
      this.elements.timer.textContent = "00:00";
    }
    this.transitionTo(STATES.READY, { statusKey: "status_ready" });
  };

  /** Stop a running recorder without turning its data into a take. */
  proto.discardActiveRecorder = function () {
    if (this.mediaRecorder && this.mediaRecorder.state !== "inactive") {
      this.ignoreRecorderStop = true;
      try {
        this.mediaRecorder.stop();
      } catch (error) {
        this.ignoreRecorderStop = false;
      }
    }
    this.releaseMediaRecorder();
    this.ignoreRecorderStop = false;
  };

  proto.releaseMediaRecorder = function () {
    if (!this.mediaRecorder) {
      return;
    }
    this.mediaRecorder.removeEventListener("dataavailable", this.handleDataAvailableBound);
    this.mediaRecorder.removeEventListener("stop", this.handleRecorderStopBound);
    this.mediaRecorder.removeEventListener("error", this.handleRecorderErrorBound);
    this.mediaRecorder = null;
  };

  proto.releaseMediaStream = function () {
    this.levelMeter.close();
    if (this.mediaStream) {
      stopTracks(this.mediaStream);
      this.mediaStream = null;
    }
    this.mode.clearLivePreview(this.elements);
  };

  proto.revokeRecordingObjectUrl = function () {
    if (this.recordingObjectUrl) {
      URL.revokeObjectURL(this.recordingObjectUrl);
      this.recordingObjectUrl = null;
    }
  };

  /**
   * A normal unload tears down. The back/forward cache must never keep a
   * live microphone or camera: unfinished attempts return to Start, finished
   * takes stay reviewable and only playback pauses.
   */
  proto.handlePageHide = function (event) {
    if (!event.persisted) {
      this.destroy();
    } else if (this.preparationController || this.mediaRecorder) {
      if (this.preparationController) {
        this.preparationController.abort();
        this.preparationController = null;
      }
      this.resetToReadyState({ preserveStoredReference: true });
    } else {
      this.mode.pausePreview(this.elements);
    }
  };

  /** Release devices, timers, object URLs and listeners; never changes answers or recovery markers. */
  proto.destroy = function () {
    var self = this;
    if (this.destroyed) {
      return;
    }
    this.destroyed = true;
    this.previewAttempt += 1;
    window.removeEventListener("pagehide", this.handlePageHide);
    Object.keys(this.buttons).forEach(function (action) {
      self.buttons[action].removeEventListener("click", self.handleActionClick);
    });
    var media = this.mode.previewElement(this.elements);
    if (media) {
      media.removeEventListener("ended", this.handlePreviewEnded);
      media.removeEventListener("pause", this.handlePreviewEnded);
      media.removeEventListener("error", this.handlePreviewError);
      PREVIEW_EVENTS.forEach(function (eventName) {
        media.removeEventListener(eventName, self.updatePlaybackProgress);
      });
    }
    if (this.preparationController) {
      this.preparationController.abort();
      this.preparationController = null;
    }
    this.stopTimer();
    this.arming.destroy();
    this.discardActiveRecorder();
    this.releaseMediaStream();
    this.clearRecordingArtifacts({ preserveStoredReference: true });
    this.levelMeter.destroy();
    [this.playback, this.submissionNotice, this.soundWarning, this.technicalFailurePanel].forEach(function (element) {
      if (element) { element.remove(); }
    });
    delete this.root.__mediaRecordingQuestionController;
    var registry = window.MediaRecordingQuestion.controllers || {};
    Object.keys(registry).forEach(function (key) {
      if (registry[key] === self) { delete registry[key]; }
    });
  };

  // Helpers and constants for the controller extensions (capture, review,
  // answer, status view), which add their methods to the same prototype.
  shared.ControllerSupport = Object.freeze({
    STATES: STATES,
    STATE_CLASS_PREFIX: STATE_CLASS_PREFIX,
    START_ERROR_STATUS: START_ERROR_STATUS,
    ACTION_METHODS: ACTION_METHODS,
    BUTTON_LABELS: BUTTON_LABELS,
    PREVIEW_EVENTS: PREVIEW_EVENTS,
    debugLog: debugLog,
    formatDuration: formatDuration,
    generateAttemptId: generateAttemptId,
    stopTracks: stopTracks,
  });

  window.MediaRecordingQuestion = shared;
  shared.STATES = STATES;
  shared.Controller = MediaRecordingController;

  /*
   * Layout diagnostics for phones, only with ?mrqdebug=1 in the URL: a panel
   * with the sizes of the video elements, refreshed twice a second. Shows
   * nothing about the respondent and sends nothing anywhere.
   */
  function startLayoutDebug() {
    // LimeSurvey's next pages are POSTs to the bare survey URL, so the flag is
    // remembered for this tab once seen; ?mrqdebug=0 switches it off again.
    var storage = null;
    try {
      storage = window.sessionStorage;
    } catch (error) {
      storage = null;
    }
    if (/[?&]mrqdebug=0(&|$)/.test(window.location.search) && storage) {
      storage.removeItem("mrqdebug");
    }
    var requested = /[?&#]mrqdebug=1(&|$)/.test(window.location.search + window.location.hash);
    if (requested && storage) {
      storage.setItem("mrqdebug", "1");
    }
    if (!(requested || (storage && storage.getItem("mrqdebug") === "1")) || document.querySelector("[data-mrq-debug]")) {
      return;
    }
    var panel = document.createElement("pre");
    panel.setAttribute("data-mrq-debug", "");
    panel.style.cssText = "position:fixed;left:0;right:0;bottom:0;z-index:99999;margin:0;padding:6px;" +
      "max-height:45vh;overflow:auto;font:11px/1.3 monospace;background:rgba(0,0,0,0.8);color:#fff;white-space:pre-wrap;pointer-events:none";
    document.body.appendChild(panel);

    var describe = function (name, video) {
      if (!video) {
        return name + ": -";
      }
      var style = window.getComputedStyle(video);
      var rect = video.getBoundingClientRect();
      var track = video.srcObject && video.srcObject.getVideoTracks ? video.srcObject.getVideoTracks()[0] : null;
      var settings = track && track.getSettings ? track.getSettings() : null;
      return name + (video.hidden ? " (hidden)" : "") +
        "\n  box " + Math.round(rect.width) + "x" + Math.round(rect.height) +
        " client " + video.clientWidth + "x" + video.clientHeight +
        "\n  video " + video.videoWidth + "x" + video.videoHeight +
        (settings ? " track " + settings.width + "x" + settings.height : "") +
        "\n  css w " + style.width + " h " + style.height + " fit " + style.objectFit +
        " ratio " + style.aspectRatio + " display " + style.display +
        "\n  attr " + (video.getAttribute("width") || "-") + "x" + (video.getAttribute("height") || "-");
    };

    window.setInterval(function () {
      var lines = ["mrqdebug  viewport " + window.innerWidth + "x" + window.innerHeight + " dpr " + window.devicePixelRatio];
      Array.prototype.forEach.call(document.querySelectorAll("[data-mrq-root]"), function (root) {
        var preview = root.querySelector("[data-mrq-preview]");
        var rect = preview ? preview.getBoundingClientRect() : null;
        lines.push("state " + root.getAttribute("data-mrq-state") +
          (rect ? "  preview " + Math.round(rect.width) + "x" + Math.round(rect.height) : "") +
          (preview ? "  ratio " + (preview.style.getPropertyValue("--mrq-video-ratio") || "default") : ""));
        lines.push(describe("live", root.querySelector("[data-mrq-video-live]")));
        lines.push(describe("recorded", root.querySelector("[data-mrq-video-recorded]")));
      });
      panel.textContent = lines.join("\n");
    }, 500);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", startLayoutDebug);
  } else {
    startLayoutDebug();
  }
})();
