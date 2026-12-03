// SPDX-License-Identifier: GPL-3.0-only

/*
 * Controller extension. Review of a finished take: preview playback of the recorded media and its
 * progress display.
 * Adds methods to MediaRecordingQuestion.Controller (media-recording-question.js),
 * which must load first; AssetRegistry::FRONTEND_SCRIPTS lists the order.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  if (!shared.Controller || !shared.ControllerSupport) {
    throw new Error("media-recording-question.js must load before media-recording-review.js.");
  }
  var StateRules = shared.StateRules;
  var STATES = shared.ControllerSupport.STATES;
  var formatDuration = shared.ControllerSupport.formatDuration;
  var proto = shared.Controller.prototype;

  // ---------------------------------------------------------------------------
  // Review and preview
  // ---------------------------------------------------------------------------

  proto.playPreview = function () {
    if (this.state === STATES.PREVIEWING) {
      this.mode.pausePreview(this.elements);
      this.handlePreviewEnded();
      return;
    }
    if (!this.recordingBlob || !StateRules.isTerminal(this.state)) {
      return;
    }

    var media = this.mode.previewElement(this.elements);
    if (media && (media.ended || media.error)) {
      // Streaming WebM may lack a seek index: reload for replay/retry instead
      // of seeking. Paused playback stays intact so Preview resumes in place.
      // load() and play() stay in this click handler for Safari activation.
      media.load();
      this.updatePlaybackProgress();
    }
    this.previousTerminalState = this.state;
    this.transitionTo(STATES.PREVIEWING, { statusKey: "status_previewing" });
    var attempt = ++this.previewAttempt;
    this.mode.playPreview(this.elements).catch(function () {
      // Upload or discard can intentionally interrupt a pending play().
      if (attempt === this.previewAttempt && !this.destroyed) {
        this.handlePreviewError();
      }
    }.bind(this));
  };

  proto.handlePreviewEnded = function () {
    if (this.state !== STATES.PREVIEWING) {
      return;
    }
    var returnState = this.previousTerminalState || STATES.STOPPED;
    this.transitionTo(returnState, { statusKey: StateRules.previewReturnStatusKey(returnState) });
  };

  /** Return to review with a notice; the take and any saved answer stay intact. */
  proto.handlePreviewError = function () {
    if (this.destroyed || this.state !== STATES.PREVIEWING) {
      return;
    }
    this.handlePreviewEnded();
    this.showNotice(this.translate("preview_failed"));
  };

  proto.bindRecordedPreview = function () {
    if (!this.recordingBlob || this.recordingBlob.size === 0) {
      return;
    }
    this.revokeRecordingObjectUrl();
    this.recordingObjectUrl = URL.createObjectURL(this.recordingBlob);
    this.mode.bindRecordedPreview(this.elements, this.recordingObjectUrl);
    this.updatePlaybackProgress();
  };

  proto.updatePlaybackProgress = function () {
    if (!this.playback) {
      return;
    }
    this.playback.hidden = !this.recordingBlob;
    var media = this.mode.previewElement(this.elements);
    // MediaRecorder WebM blobs may lack a finite duration; the captured
    // active duration (excluding pauses) is the fallback.
    var total = media && Number.isFinite(media.duration) && media.duration > 0
      ? media.duration : this.getElapsedDurationMs() / 1000;
    var current = media && Number.isFinite(media.currentTime) ? media.currentTime : 0;
    current = media && media.ended ? total : Math.min(current, total);
    var progress = this.playback.querySelector("progress");
    progress.max = total || 1;
    progress.value = current;
    progress.setAttribute("aria-label", this.translate("button_play_preview"));
    this.playback.querySelector("span").textContent = formatDuration(current * 1000) + " / " + formatDuration(total * 1000);
  };
})();
