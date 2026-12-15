// SPDX-License-Identifier: GPL-3.0-only

/*
 * Microphone level measurement and the level meter shown while recording.
 *
 * The meter tells respondents immediately when no sound arrives (muted or
 * wrong microphone) and lets the controller warn about a silent take.
 */
(function () {
  "use strict";

  // Peak below this is treated as "no sound". Production recordings without
  // sound were mostly digital zero (-91 dB); speech in a quiet room peaks far
  // above -50 dBFS even with browser noise suppression.
  var SILENCE_THRESHOLD_DBFS = -50;
  // Hint while recording once this long passes without sound.
  var LIVE_SILENCE_HINT_MS = 5000;
  var SAMPLE_INTERVAL_MS = 50;
  // The bar spans -60..0 dBFS; speech normally fills half or more.
  var METER_FLOOR_DBFS = -60;

  function toDbfs(linearPeak) {
    return 20 * Math.log10(Math.max(linearPeak, 1e-9));
  }

  function isSilentPeak(peakDbfs) {
    return typeof peakDbfs === "number" && peakDbfs < SILENCE_THRESHOLD_DBFS;
  }

  /*
   * Web Audio peak monitor for one stream. An unavailable or suspended audio
   * context reports an unknown (null) level, never silence, so measurement
   * problems cannot produce false warnings.
   */
  function createLevelMonitor() {
    var AudioContextClass = window.AudioContext || window.webkitAudioContext;
    var context;
    if (!AudioContextClass) {
      return null;
    }
    try {
      context = new AudioContextClass();
    } catch (error) {
      return null;
    }

    var source = null;
    var analyser = null;
    var buffer = null;
    var measuring = false;
    var measuredPeak = 0;
    var measuredSamples = 0;

    return {
      attach: function (stream) {
        try {
          source = context.createMediaStreamSource(stream);
          analyser = context.createAnalyser();
          analyser.fftSize = 2048;
          buffer = new Float32Array(analyser.fftSize);
          source.connect(analyser);
          if (context.state === "suspended") {
            Promise.resolve(context.resume()).catch(function () {});
          }
        } catch (error) {
          analyser = null;
        }
      },
      /** Current linear peak (0..1), or null when unmeasurable. */
      sample: function () {
        if (!analyser || context.state !== "running") {
          return null;
        }
        analyser.getFloatTimeDomainData(buffer);
        var peak = 0;
        for (var i = 0; i < buffer.length; i += 1) {
          peak = Math.max(peak, Math.abs(buffer[i]));
        }
        if (measuring) {
          measuredSamples += 1;
          measuredPeak = Math.max(measuredPeak, peak);
        }
        return peak;
      },
      setMeasuring: function (value) {
        measuring = Boolean(value);
      },
      /** Loudest peak while measuring, or null when nothing was measured. */
      measuredPeakDbfs: function () {
        return measuredSamples ? toDbfs(measuredPeak) : null;
      },
      close: function () {
        try {
          if (source) { source.disconnect(); }
        } catch (error) {
          // The graph is discarded either way.
        }
        source = null;
        analyser = null;
        if (context.state !== "closed") {
          Promise.resolve(context.close()).catch(function () {});
        }
      },
    };
  }

  /**
   * @param {{root: Element, status: ?Element, actions: ?Element,
   *   translate: function(string): string,
   *   onLiveSilence: function(boolean): void}} options
   */
  function LevelMeter(options) {
    this.options = options;
    this.monitor = null;
    this.element = null;
    this.interval = null;
    this.measuring = false;
    this.lastSoundAt = 0;
  }

  /** Must run synchronously in the Start click: iOS only runs audio contexts created during a gesture. */
  LevelMeter.prototype.prepare = function () {
    this.close();
    this.monitor = createLevelMonitor();
  };

  /** Measure the stream and show the meter while devices are open. */
  LevelMeter.prototype.attach = function (stream) {
    if (!this.monitor) {
      return;
    }
    this.monitor.attach(stream);
    this.ensureElement();
    this.element.querySelector(".mrq__level-label").textContent = this.options.translate("level_label");
    this.interval = window.setInterval(this.tick.bind(this), SAMPLE_INTERVAL_MS);
  };

  /** Measuring spans exactly the recording time (not countdown or pauses). */
  LevelMeter.prototype.setMeasuring = function (measuring) {
    this.measuring = Boolean(measuring);
    this.lastSoundAt = Date.now();
    if (this.monitor) {
      this.monitor.setMeasuring(this.measuring);
    }
  };

  LevelMeter.prototype.isSilentTake = function () {
    return isSilentPeak(this.monitor ? this.monitor.measuredPeakDbfs() : null);
  };

  LevelMeter.prototype.tick = function () {
    var peak = this.monitor ? this.monitor.sample() : null;
    if (peak === null) {
      this.setShown(false);
      return;
    }
    var width = Math.max(0, Math.min(100, ((toDbfs(peak) - METER_FLOOR_DBFS) / -METER_FLOOR_DBFS) * 100));
    this.setShown(true);
    this.element.querySelector(".mrq__level-bar").style.width = width.toFixed(0) + "%";

    if (!this.measuring) {
      return;
    }
    if (toDbfs(peak) >= SILENCE_THRESHOLD_DBFS) {
      this.lastSoundAt = Date.now();
    }
    this.options.onLiveSilence(Date.now() - this.lastSoundAt > LIVE_SILENCE_HINT_MS);
  };

  LevelMeter.prototype.ensureElement = function () {
    if (this.element) {
      return;
    }
    var statusRow = this.options.status ? this.options.status.parentElement : null;
    this.element = document.createElement("div");
    this.element.className = "mrq__level mrq__level--idle";
    // Decorative: a continuously changing value would flood screen readers.
    this.element.setAttribute("aria-hidden", "true");
    this.element.innerHTML = '<span class="mrq__level-label"></span><span class="mrq__level-track"><span class="mrq__level-bar"></span></span>';
    if (statusRow && statusRow !== this.options.root) {
      statusRow.insertAdjacentElement("afterend", this.element);
    } else if (this.options.actions) {
      this.options.actions.insertAdjacentElement("beforebegin", this.element);
    } else {
      this.options.root.appendChild(this.element);
    }
  };

  /*
   * Once created, the meter keeps its row and is only made invisible: if it
   * disappeared after Finish, the buttons below would move up under the
   * respondent's finger (issue #2).
   */
  LevelMeter.prototype.setShown = function (shown) {
    if (this.element) {
      this.element.classList.toggle("mrq__level--idle", !shown);
    }
  };

  /** Stop sampling, hide the meter and release the audio context. */
  LevelMeter.prototype.close = function () {
    if (this.interval) {
      window.clearInterval(this.interval);
      this.interval = null;
    }
    this.setShown(false);
    if (this.monitor) {
      this.monitor.close();
      this.monitor = null;
    }
    this.measuring = false;
  };

  LevelMeter.prototype.destroy = function () {
    this.close();
    if (this.element) {
      this.element.remove();
      this.element = null;
    }
  };

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.LevelMeter = LevelMeter;
})();
