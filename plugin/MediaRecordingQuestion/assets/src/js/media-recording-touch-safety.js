// SPDX-License-Identifier: GPL-3.0-only

/*
 * Touch-screen safety for the recorder buttons (GitHub issue #2).
 *
 * On phones a double tap, a ghost click or a fat-finger tap can reach a
 * button that appeared only because of the previous tap. Two guards keep
 * such a stray tap from losing a recording:
 *
 * - Arming: a button that has just become usable ignores pointer clicks for
 *   a short time. Keyboard activation (Enter or Space) is never delayed,
 *   because it is always deliberate.
 * - Confirmation: Discard and Delete ask in an in-page <dialog> whose Yes
 *   button stays disabled for a moment, with the safe "Keep" button focused.
 *   A queued second tap therefore hits a disabled button or "Keep".
 *
 * The browser tests shorten both delays through window.MediaRecordingQuestionTiming;
 * survey pages never set it.
 */
(function () {
  "use strict";

  var DEFAULT_TIMING = Object.freeze({
    // Longer than the usual double-tap interval (about 300 ms).
    armingDelayMs: 400,
    confirmDelayMs: 500,
  });

  /** Delays in milliseconds; read on every use so tests can change them. */
  function timing() {
    var override = window.MediaRecordingQuestionTiming || {};
    return {
      armingDelayMs: numberOr(override.armingDelayMs, DEFAULT_TIMING.armingDelayMs),
      confirmDelayMs: numberOr(override.confirmDelayMs, DEFAULT_TIMING.confirmDelayMs),
    };
  }

  function numberOr(value, fallback) {
    return typeof value === "number" && value >= 0 ? value : fallback;
  }

  /**
   * A mouse or touch click reports how often the pointer was pressed
   * (detail >= 1). Clicks synthesized by Enter or Space report 0.
   */
  function isPointerClick(event) {
    return Boolean(event) && event.detail > 0;
  }

  // ---------------------------------------------------------------------------
  // Arming of buttons that just became usable
  // ---------------------------------------------------------------------------

  var ARMING_ATTRIBUTE = "data-mrq-arming";

  /**
   * Tracks per button when it may accept pointer clicks again. A button is
   * armed anew whenever it turns usable (visible and enabled) or changes its
   * label, because then it means something else than a moment ago.
   */
  function ButtonArming() {
    this.armedAt = {};
    this.lastSeen = {};
    this.timers = {};
  }

  /**
   * Record the button's current look; arm it if it just became usable.
   * The first call per button only records, so buttons shown on page load
   * react at once.
   */
  ButtonArming.prototype.observe = function (action, button) {
    var usable = !button.hidden && !button.disabled;
    var label = button.textContent;
    var previous = this.lastSeen[action];
    this.lastSeen[action] = { usable: usable, label: label };

    if (previous && usable && (!previous.usable || previous.label !== label)) {
      this.arm(action, button);
    }
  };

  ButtonArming.prototype.arm = function (action, button) {
    var delay = timing().armingDelayMs;
    window.clearTimeout(this.timers[action]);
    if (delay === 0) {
      this.armedAt[action] = 0;
      button.removeAttribute(ARMING_ATTRIBUTE);
      return;
    }
    this.armedAt[action] = Date.now() + delay;
    // Exposed for styling and tests; the click check uses armedAt.
    button.setAttribute(ARMING_ATTRIBUTE, "1");
    this.timers[action] = window.setTimeout(function () {
      button.removeAttribute(ARMING_ATTRIBUTE);
    }, delay);
  };

  /** True when a click on this button must be ignored as a stray tap. */
  ButtonArming.prototype.rejects = function (action, event) {
    return isPointerClick(event) && Date.now() < (this.armedAt[action] || 0);
  };

  ButtonArming.prototype.destroy = function () {
    var timers = this.timers;
    Object.keys(timers).forEach(function (action) {
      window.clearTimeout(timers[action]);
    });
    this.timers = {};
  };

  // ---------------------------------------------------------------------------
  // In-page confirmation
  // ---------------------------------------------------------------------------

  var dialogCounter = 0;

  /**
   * Ask before a destructive action. Resolves true only when the respondent
   * chooses Yes; Keep, Escape and closing the dialog resolve false.
   *
   * @param {Element} host element the dialog is placed in (the recorder shell,
   *   so the plugin's scoped styles apply)
   * @param {{message: string, confirmLabel: string, keepLabel: string}} texts
   * @return {Promise<boolean>}
   */
  function confirmDestructive(host, texts) {
    if (typeof window.HTMLDialogElement !== "function") {
      // Browsers without <dialog> (iOS before 15.4) keep the native confirm.
      return Promise.resolve(window.confirm(texts.message));
    }

    var dialog = buildConfirmDialog(texts);
    var keep = dialog.querySelector("[data-mrq-confirm=keep]");
    var yes = dialog.querySelector("[data-mrq-confirm=yes]");
    host.appendChild(dialog);

    return new Promise(function (resolve) {
      var enableTimer = null;

      function finish(confirmed) {
        window.clearTimeout(enableTimer);
        if (dialog.open) {
          dialog.close();
        }
        dialog.remove();
        resolve(confirmed);
      }

      keep.addEventListener("click", function () { finish(false); });
      yes.addEventListener("click", function () {
        if (!yes.disabled) { finish(true); }
      });
      // Escape fires "cancel"; treat it as Keep.
      dialog.addEventListener("cancel", function (event) {
        event.preventDefault();
        finish(false);
      });

      dialog.showModal();
      keep.focus();

      var delay = timing().confirmDelayMs;
      if (delay === 0) {
        yes.disabled = false;
      } else {
        enableTimer = window.setTimeout(function () { yes.disabled = false; }, delay);
      }
    });
  }

  function buildConfirmDialog(texts) {
    var id = "mrq-confirm-" + (++dialogCounter);
    var dialog = document.createElement("dialog");
    dialog.className = "mrq__confirm";
    dialog.setAttribute("role", "alertdialog");
    dialog.setAttribute("aria-describedby", id + "-message");
    dialog.setAttribute("aria-labelledby", id + "-message");

    var message = document.createElement("p");
    message.className = "mrq__confirm-message";
    message.id = id + "-message";
    message.textContent = texts.message;

    var buttons = document.createElement("div");
    buttons.className = "mrq__confirm-actions";
    // Keep comes first in keyboard order and is focused on open.
    buttons.appendChild(confirmButton("keep", "btn btn-outline-secondary", texts.keepLabel, false));
    buttons.appendChild(confirmButton("yes", "btn btn-danger", texts.confirmLabel, true));

    dialog.appendChild(message);
    dialog.appendChild(buttons);
    return dialog;
  }

  function confirmButton(role, className, label, disabled) {
    var button = document.createElement("button");
    button.type = "button";
    button.className = "mrq__button mrq__confirm-button " + className;
    button.setAttribute("data-mrq-confirm", role);
    button.textContent = label;
    button.disabled = disabled;
    return button;
  }

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.TouchSafety = Object.freeze({
    timing: timing,
    isPointerClick: isPointerClick,
    ButtonArming: ButtonArming,
    confirmDestructive: confirmDestructive,
  });
})();
