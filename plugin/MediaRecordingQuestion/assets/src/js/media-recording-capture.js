// SPDX-License-Identifier: GPL-3.0-only

/*
 * Controller extension. Recording: device access, countdown, MediaRecorder start/pause/resume/stop,
 * turning the recorded chunks into a take, and the elapsed-time display with
 * the maximum-duration stop.
 * Adds methods to MediaRecordingQuestion.Controller (media-recording-question.js),
 * which must load first; AssetRegistry::FRONTEND_SCRIPTS lists the order.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  if (!shared.Controller || !shared.ControllerSupport) {
    throw new Error("media-recording-question.js must load before media-recording-capture.js.");
  }
  var Recorder = shared.Recorder;
  var STATES = shared.ControllerSupport.STATES;
  var START_ERROR_STATUS = shared.ControllerSupport.START_ERROR_STATUS;
  var ACTION_METHODS = shared.ControllerSupport.ACTION_METHODS;
  var debugLog = shared.ControllerSupport.debugLog;
  var formatDuration = shared.ControllerSupport.formatDuration;
  var generateAttemptId = shared.ControllerSupport.generateAttemptId;
  var stopTracks = shared.ControllerSupport.stopTracks;
  var proto = shared.Controller.prototype;

  // How long a failed recorder may take to deliver what it has.
  var RECORDER_ERROR_WAIT_MS = 2000;

  // ---------------------------------------------------------------------------
  // Recording
  // ---------------------------------------------------------------------------

  proto.handleActionClick = function (event) {
    var action = event.currentTarget.getAttribute("data-mrq-action");
    var method = ACTION_METHODS[action];
    if (this.destroyed || !method) {
      return;
    }
    // A tap that arrives right after the button appeared is most likely the
    // second tap of a double tap meant for the previous button (issue #2).
    if (this.arming.rejects(action, event)) {
      debugLog("info", this.config, "Ignored a tap on a button that had just appeared: " + action);
      return;
    }
    this[method]();
  };

  proto.start = async function () {
    if (!this.isSupported || !this.hasAnswerFieldBinding) {
      return;
    }
    if (this.state !== STATES.IDLE && this.state !== STATES.READY) {
      return;
    }

    // Must run before the first await (iOS audio contexts need the gesture).
    this.levelMeter.prepare();
    var preparation = new AbortController();
    this.preparationController = preparation;
    this.previousTerminalState = STATES.STOPPED;
    this.clearRecordingArtifacts({ preserveStoredReference: this.hasReplacementReference() });
    this.recovery.setDirtyAttemptMarker();
    this.transitionTo(STATES.REQUESTING_PERMISSION, { statusKey: this.mode.requestedAccessKey });

    try {
      var stream = await this.openDevices(preparation.signal);
      if (preparation.signal.aborted || this.destroyed) {
        stopTracks(stream);
        return;
      }
      this.useStream(stream);
      await Recorder.prepare(stream, this.config, this.elements, preparation.signal, this.showCountdown.bind(this));
      var started = await Recorder.createStartedWithRetry(
        stream, this.config, this.mode, this.elements, debugLog, preparation.signal
      );
      if (preparation.signal.aborted || this.destroyed) {
        if (started.recorder.state !== "inactive") { started.recorder.stop(); }
        return;
      }
      this.beginRecording(started);
    } catch (error) {
      if (!preparation.signal.aborted && !this.destroyed) {
        this.handleStartFailure(error);
      }
    }
  };

  /** Request devices; relax video constraints once if the camera rejects them. */
  proto.openDevices = async function (signal) {
    var constraints = this.mode.getMediaConstraints(this.config);
    try {
      return await navigator.mediaDevices.getUserMedia(constraints);
    } catch (error) {
      if (signal.aborted || this.config.variant !== "videorecording" || !Recorder.isVideoConstraintFallbackCandidate(error)) {
        throw error;
      }
      debugLog("warn", this.config, "Primary video constraints failed. Retrying with browser defaults.", {
        errorName: error.name || "",
        constraints: constraints,
      });
      return navigator.mediaDevices.getUserMedia({ video: true, audio: true });
    }
  };

  proto.useStream = function (stream) {
    this.mediaStream = stream;
    this.captureSettings = Recorder.describeCapture(stream, this.config);
    this.mode.attachLivePreview(this.elements, stream);
    this.levelMeter.attach(stream);
    this.recordedChunks = [];
    this.accumulatedDurationMs = 0;
    this.maxDurationStopRequested = false;
    this.transitionTo(STATES.PREPARING, { statusKey: "status_preparing" });
  };

  proto.showCountdown = function (seconds) {
    this.transitionTo(seconds ? STATES.COUNTDOWN : STATES.PREPARING, {
      statusKey: seconds ? "status_countdown" : "status_preparing",
      statusVars: { seconds: seconds },
    });
  };

  proto.beginRecording = function (started) {
    this.preparationController = null;
    this.activeMimeType = started.mimeType;
    this.mediaRecorder = started.recorder;
    this.mediaRecorder.addEventListener("dataavailable", this.handleDataAvailableBound);
    this.mediaRecorder.addEventListener("stop", this.handleRecorderStopBound);
    this.mediaRecorder.addEventListener("error", this.handleRecorderErrorBound);
    debugLog("debug", this.config, "Started MediaRecorder.", {
      mimeType: this.activeMimeType || "(browser default)",
      attempts: started.attemptedMimeTypes,
    });
    this.recordingStartedAt = Date.now();
    this.startTimer();
    this.levelMeter.setMeasuring(true);
    this.transitionTo(STATES.RECORDING, { statusKey: "status_recording_elapsed" });
  };

  proto.handleStartFailure = function (error) {
    this.preparationController = null;
    this.releaseMediaStream();
    this.recovery.clearDirtyAttemptMarker();
    debugLog("warn", this.config, "Unable to acquire recording devices.", {
      errorName: error && error.name ? error.name : "",
      errorMessage: error && error.message ? error.message : "",
      mediaRecorderAttempts: error && error.mediaRecorderAttempts ? error.mediaRecorderAttempts : [],
    });
    var statusKey = (error && START_ERROR_STATUS[error.name]) || this.mode.permissionDeniedKey;
    this.transitionTo(STATES.READY, { statusKey: statusKey });
    this.reportTechnicalFailure(this.technicalCheck.codeForStartError(error));
  };

  proto.pause = function () {
    if (!this.mediaRecorder || this.state !== STATES.RECORDING) {
      return;
    }
    this.mediaRecorder.pause();
    this.levelMeter.setMeasuring(false);
    this.freezeElapsedDuration();
    this.stopTimer();
    this.transitionTo(STATES.PAUSED, { statusKey: "status_paused_at" });
  };

  proto.resume = function () {
    if (!this.mediaRecorder || this.state !== STATES.PAUSED) {
      return;
    }
    this.recordingStartedAt = Date.now();
    this.mediaRecorder.resume();
    this.levelMeter.setMeasuring(true);
    this.startTimer();
    this.transitionTo(STATES.RECORDING, { statusKey: "status_recording_elapsed" });
  };

  proto.stop = function () {
    if (!this.mediaRecorder || (this.state !== STATES.RECORDING && this.state !== STATES.PAUSED)) {
      return;
    }
    if (this.state === STATES.RECORDING) {
      this.freezeElapsedDuration();
    }
    this.stopTimer();
    this.levelMeter.setMeasuring(false);
    this.setVisibleButtonsDisabled();
    this.setStatusTranslation("status_stopping");
    if (this.mediaRecorder.state !== "inactive") {
      this.mediaRecorder.stop();
    }
  };

  proto.handleDataAvailable = function (event) {
    if (event.data && event.data.size > 0) {
      this.recordedChunks.push(event.data);
    }
  };

  /**
   * The recorder has stopped: by Finish, at the maximum duration, or on its
   * own when a device disappears (unplugged microphone, phone call). In every
   * case what it recorded becomes the take.
   */
  proto.handleRecorderStop = function () {
    window.clearTimeout(this.recorderErrorTimer);
    if (this.ignoreRecorderStop) {
      this.ignoreRecorderStop = false;
      this.recordedChunks = [];
      this.releaseMediaRecorder();
      this.releaseMediaStream();
      return;
    }

    this.stopTimer();
    this.freezeElapsedDuration();
    this.levelMeter.setMeasuring(false);
    this.recordingSilent = this.levelMeter.isSilentTake();
    this.releaseMediaRecorder();
    this.releaseMediaStream();
    this.maxDurationStopRequested = false;

    if (!this.recordedChunks.length) {
      this.transitionTo(STATES.READY, { statusKey: "status_recording_failed_no_data" });
      this.reportTechnicalFailure("NO_DATA");
      return;
    }

    this.storeTake();
    if (this.preparedUpload.size > this.config.constraints.maxFileSizeBytes) {
      // Saving again cannot help; the respondent discards and records anew.
      this.uploadRetryable = false;
      this.transitionTo(STATES.UPLOAD_ERROR, { statusKey: "status_recording_too_large" });
      return;
    }

    this.checkRejectionKey = this.technicalCheck.rejectionForTake({
      silent: this.recordingSilent,
      durationMs: this.getElapsedDurationMs(),
    }) || this.minimumDurationRejection();
    this.transitionTo(STATES.STOPPED, { statusKey: "status_recording_ready" });
    if (this.recordingSilent) {
      this.reportTechnicalFailure("NO_SOUND");
    }
  };

  /** The author's minimum duration (any question): a shorter take cannot be saved. */
  proto.minimumDurationRejection = function () {
    var minSeconds = this.config.constraints.minDurationSeconds || 0;
    return minSeconds > 0 && this.getElapsedDurationMs() < minSeconds * 1000 ? "take_too_short" : "";
  };

  /** Turn the recorded chunks into the reviewable take and its upload payload. */
  proto.storeTake = function () {
    // Prefer the type of the delivered data: some browsers (iOS Safari)
    // accept a requested MIME type but write a different container.
    var mimeType = (this.recordedChunks[0] && this.recordedChunks[0].type) || this.activeMimeType || "";
    var prefix = this.config.variant === "videorecording" ? "video-recording-" : "audio-recording-";
    this.recordingBlob = new Blob(this.recordedChunks, { type: mimeType });
    this.recordedChunks = [];
    this.uploadRetryable = true;
    this.preparedUpload = {
      attemptId: generateAttemptId(),
      blob: this.recordingBlob,
      mimeType: this.recordingBlob.type,
      size: this.recordingBlob.size,
      durationMs: this.getElapsedDurationMs(),
      fileName: prefix + new Date().toISOString().replace(/[:.]/g, "-") + "." + Recorder.getMimeExtension(this.recordingBlob.type),
      previousFileReference: this.previousFileReferenceForReplacement || "",
      capture: this.captureSettings || null,
    };
    this.bindRecordedPreview();
  };

  /**
   * After an error the browser still delivers what was recorded and then
   * "stop", so the take is kept. The timer covers browsers that send nothing.
   */
  proto.handleRecorderError = function () {
    window.clearTimeout(this.recorderErrorTimer);
    this.recorderErrorTimer = window.setTimeout(this.giveUpRecorder.bind(this), RECORDER_ERROR_WAIT_MS);
  };

  proto.giveUpRecorder = function () {
    if (this.destroyed || !this.mediaRecorder) {
      return;
    }
    this.stopTimer();
    this.releaseMediaRecorder();
    this.releaseMediaStream();
    this.recovery.clearDirtyAttemptMarker();
    this.transitionTo(STATES.READY, { statusKey: "status_recording_failed_retry" });
    this.reportTechnicalFailure("RECORDER_ERROR");
  };

  proto.handleLiveSilence = function (silent) {
    if (this.state === STATES.RECORDING) {
      this.setSoundWarning(silent ? "warning_no_sound_live" : "");
    }
  };


  // ---------------------------------------------------------------------------
  // Timer
  // ---------------------------------------------------------------------------

  proto.startTimer = function () {
    this.stopTimer();
    this.updateTimer();
    this.timerHandle = window.setInterval(this.updateTimer.bind(this), 250);
  };

  proto.stopTimer = function () {
    if (this.timerHandle) {
      window.clearInterval(this.timerHandle);
      this.timerHandle = null;
    }
  };

  /**
   * The clock runs on while a phone is locked and the page is asleep, so it
   * can be far beyond the limit when the page wakes up. The recording itself
   * never is: the service measures it, and would refuse a longer duration.
   */
  proto.freezeElapsedDuration = function () {
    if (this.recordingStartedAt) {
      this.accumulatedDurationMs += Date.now() - this.recordingStartedAt;
      this.recordingStartedAt = null;
    }
    var limitMs = this.config.constraints.maxDurationSeconds * 1000;
    if (limitMs > 0) {
      this.accumulatedDurationMs = Math.min(this.accumulatedDurationMs, limitMs);
    }
    this.updateTimer();
  };

  /** Active recording time; pauses are excluded. */
  proto.getElapsedDurationMs = function () {
    return this.accumulatedDurationMs + (this.recordingStartedAt ? Date.now() - this.recordingStartedAt : 0);
  };

  proto.getFormattedElapsed = function () {
    return formatDuration(this.getElapsedDurationMs());
  };

  proto.updateTimer = function () {
    var elapsedMs = this.getElapsedDurationMs();
    if (this.elements.timer) {
      this.elements.timer.textContent = formatDuration(elapsedMs);
    }
    this.updateTimerVisibility();
    if (this.state !== STATES.RECORDING) {
      return;
    }
    this.setStatusTranslation("status_recording_elapsed", { elapsed: formatDuration(elapsedMs) });
    var limitMs = this.config.constraints.maxDurationSeconds * 1000;
    if (limitMs > 0 && elapsedMs >= limitMs) {
      this.handleMaxDurationReached();
    }
  };

  proto.updateTimerVisibility = function () {
    if (this.elements.timer) {
      var running = this.state === STATES.RECORDING || this.state === STATES.PAUSED;
      this.elements.timer.hidden = !this.config.showTimer || !(running || this.getElapsedDurationMs() > 0);
    }
  };

  proto.handleMaxDurationReached = function () {
    if (this.state !== STATES.RECORDING || this.maxDurationStopRequested) {
      return;
    }
    // stop() freezes the timer, which synchronously refreshes it. Guard that
    // refresh so reaching the limit cannot recursively call stop().
    this.maxDurationStopRequested = true;
    this.setStatusTranslation("status_max_duration_reached");
    this.stop();
  };
})();
