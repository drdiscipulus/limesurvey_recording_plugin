// SPDX-License-Identifier: GPL-3.0-only

/*
 * Controller extension. What the page around the recorder does to a running
 * attempt: the respondent leaves or reloads the page, the browser keeps it in
 * its back-forward cache, or LimeSurvey hides the question because its
 * condition is no longer met.
 * Adds methods to MediaRecordingQuestion.Controller (media-recording-question.js),
 * which must load first; AssetRegistry::FRONTEND_SCRIPTS lists the order.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  if (!shared.Controller) {
    throw new Error("media-recording-question.js must load before media-recording-page-events.js.");
  }
  var StateRules = shared.StateRules;
  var proto = shared.Controller.prototype;

  proto.bindPageEvents = function () {
    window.addEventListener("pagehide", this.handlePageHide);
    // LimeSurvey announces hidden questions and groups with a jQuery event.
    if (window.jQuery) {
      window.jQuery(document).on("relevance:off", this.handleRelevanceOff);
    }
  };

  proto.unbindPageEvents = function () {
    window.removeEventListener("pagehide", this.handlePageHide);
    window.removeEventListener("beforeunload", this.handleBeforeUnload);
    if (window.jQuery) {
      window.jQuery(document).off("relevance:off", this.handleRelevanceOff);
    }
  };

  /** False while LimeSurvey hides the question (its condition is not met). */
  proto.isVisible = function () {
    return this.root.getClientRects().length > 0;
  };

  proto.hasRunningAttempt = function () {
    return Boolean(this.preparationController || this.mediaRecorder);
  };

  /** End device preparation or recording without a take; a saved answer stays. */
  proto.abandonAttempt = function () {
    if (this.preparationController) {
      this.preparationController.abort();
      this.preparationController = null;
    }
    this.resetToReadyState({ preserveStoredReference: true });
  };

  /**
   * Nobody can see or stop a recorder in a hidden question, so microphone and
   * camera are switched off. A finished take stays: the question may come back.
   */
  proto.handleRelevanceOff = function () {
    if (this.hasRunningAttempt() && !this.isVisible()) {
      this.abandonAttempt();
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
    } else if (this.hasRunningAttempt()) {
      this.abandonAttempt();
    } else {
      this.mode.pausePreview(this.elements);
    }
  };

  /**
   * Back, reload and closing the tab would drop an unsaved take without a
   * word, so the browser asks first. The listener exists only while there is
   * something to lose: it keeps some browsers from caching the page. iOS
   * Safari never asks.
   */
  proto.updateUnloadGuard = function () {
    window.removeEventListener("beforeunload", this.handleBeforeUnload);
    if (!this.screenOutRequested && StateRules.hasUnsavedTake(this.snapshot())) {
      window.addEventListener("beforeunload", this.handleBeforeUnload);
    }
  };

  /** LimeSurvey drops the answer of a hidden question, so its take is no reason to ask. */
  proto.handleBeforeUnload = function (event) {
    if (!this.screenOutRequested && this.isVisible()) {
      event.preventDefault();
      event.returnValue = "";
    }
  };
})();
