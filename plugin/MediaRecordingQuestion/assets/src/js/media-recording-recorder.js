// SPDX-License-Identifier: GPL-3.0-only

/*
 * MediaRecorder setup and audio/video adapters for MediaRecordingQuestion.
 *
 * Browser format probing and device-constraint fallbacks live here so the main
 * controller can remain focused on respondent-visible state transitions.
 */
(function () {
  "use strict";

  function ensureArray(value) {
    return Array.isArray(value) ? value : [];
  }

  function startError(name, message) {
    var error = new Error(message);
    error.name = name;
    return error;
  }

  function wait(ms, signal) {
    return new Promise(function (resolve, reject) {
      function abort() {
        window.clearTimeout(timer);
        reject(startError("AbortError", "Recording preparation cancelled."));
      }
      var timer = window.setTimeout(function () {
        if (signal) { signal.removeEventListener("abort", abort); }
        resolve();
      }, ms);
      if (signal) {
        if (signal.aborted) { abort(); }
        else { signal.addEventListener("abort", abort, { once: true }); }
      }
    });
  }

  function tracksReady(stream, isVideo) {
    var audio = stream.getAudioTracks();
    var video = stream.getVideoTracks();
    var required = audio.concat(isVideo ? video : []);
    if (!audio.length || (isVideo && !video.length) || required.some(function (track) { return track.readyState === "ended"; })) {
      throw startError("NotReadableError", "A required recording device is unavailable.");
    }
    // Silence is valid input: never require an audio volume threshold.
    return required.every(function (track) { return track.readyState === "live" && track.enabled && !track.muted; });
  }

  function waitForDevicesReady(stream, isVideo, elements, signal) {
    return new Promise(function (resolve, reject) {
      var preview = isVideo ? elements.videoLive : null;
      var frameCount = 0;
      var frameHandle = null;
      var initialTime = preview ? preview.currentTime : 0;
      var settled = false;
      var interval;
      var timeout;
      function finish(error) {
        if (settled) { return; }
        settled = true;
        window.clearInterval(interval);
        window.clearTimeout(timeout);
        if (signal) { signal.removeEventListener("abort", abort); }
        if (frameHandle !== null && preview.cancelVideoFrameCallback) { preview.cancelVideoFrameCallback(frameHandle); }
        if (error) { reject(error); } else { resolve(); }
      }
      function abort() { finish(startError("AbortError", "Recording preparation cancelled.")); }
      function check() {
        try {
          if (signal && signal.aborted) { abort(); return; }
          var videoReady = !isVideo || (preview && preview.readyState >= 2 && preview.videoWidth > 0 && preview.videoHeight > 0 &&
            (typeof preview.requestVideoFrameCallback === "function" ? frameCount >= 2 : preview.currentTime > initialTime));
          if (tracksReady(stream, isVideo) && videoReady) { finish(); }
        } catch (error) { finish(error); }
      }
      function onFrame() {
        if (settled) { return; }
        frameCount += 1;
        check();
        if (!settled) { frameHandle = preview.requestVideoFrameCallback(onFrame); }
      }
      if (signal && signal.aborted) { abort(); return; }
      if (signal) { signal.addEventListener("abort", abort, { once: true }); }
      timeout = window.setTimeout(function () { finish(startError("DeviceReadyTimeout", "Recording devices did not become ready.")); }, 10000);
      interval = window.setInterval(check, 50);
      if (isVideo) {
        if (!preview) { finish(startError("NotReadableError", "Camera preview is unavailable.")); return; }
        if (typeof preview.requestVideoFrameCallback === "function") { frameHandle = preview.requestVideoFrameCallback(onFrame); }
        Promise.resolve(preview.play()).catch(finish);
      }
      check();
    });
  }

  async function prepare(stream, config, elements, signal, onCountdown) {
    var isVideo = config.variant === "videorecording";
    await waitForDevicesReady(stream, isVideo, elements, signal);
    for (var seconds = 3; seconds > 0; seconds -= 1) {
      if (!tracksReady(stream, isVideo)) { throw startError("NotReadableError", "Recording device stopped delivering data."); }
      onCountdown(seconds);
      await wait(1000, signal);
    }
    // A device can stall during the countdown. Check fresh video frames again
    // rather than relying on a cached readiness result.
    onCountdown(0);
    await waitForDevicesReady(stream, isVideo, elements, signal);
  }

  function getMimeExtension(mimeType) {
    var normalized = String(mimeType || "").toLowerCase();

    if (normalized.indexOf("mp4") !== -1) {
      return "mp4";
    }

    if (normalized.indexOf("ogg") !== -1) {
      return "ogg";
    }

    if (normalized.indexOf("wav") !== -1) {
      return "wav";
    }

    return "webm";
  }

  function dedupeMimeCandidates(candidates) {
    var seen = {};

    return ensureArray(candidates).filter(function (candidate) {
      var normalized = String(candidate || "").trim();

      if (!normalized || seen[normalized]) {
        return false;
      }

      seen[normalized] = true;
      return true;
    });
  }

  function buildRecorderMimeCandidates(config, mode) {
    var configured = ensureArray(config && config.constraints && config.constraints.allowedMimeTypes);
    var defaults = ensureArray(
      mode && typeof mode.getDefaultMimeTypes === "function" ? mode.getDefaultMimeTypes() : []
    );
    var candidates = dedupeMimeCandidates(configured.concat(defaults));

    if (!window.MediaRecorder || typeof window.MediaRecorder.isTypeSupported !== "function") {
      candidates.push("");
      return dedupeMimeCandidates(candidates);
    }

    candidates = candidates.filter(function (candidate) {
      try {
        return window.MediaRecorder.isTypeSupported(candidate);
      } catch (error) {
        return false;
      }
    });
    candidates.push("");

    return dedupeMimeCandidates(candidates);
  }

  function createStartedMediaRecorder(stream, config, mode) {
    var mimeCandidates = buildRecorderMimeCandidates(config, mode);
    var attempts = [];
    var lastError = null;

    for (var i = 0; i < mimeCandidates.length; i += 1) {
      var mimeType = mimeCandidates[i];
      var recorderOptions = mode.getRecorderOptions(config, mimeType);
      var recorder = null;

      try {
        recorder = new MediaRecorder(stream, recorderOptions);
        recorder.start();

        return {
          recorder: recorder,
          mimeType: recorder.mimeType || recorderOptions.mimeType || mimeType || "",
          recorderOptions: recorderOptions,
          attemptedMimeTypes: attempts,
        };
      } catch (error) {
        attempts.push({
          mimeType: mimeType || "(browser default)",
          errorName: error && error.name ? error.name : "",
          errorMessage: error && error.message ? error.message : "",
        });

        if (recorder && recorder.state !== "inactive") {
          try {
            recorder.stop();
          } catch (stopError) {
            // Ignore cleanup errors while probing candidate MIME types.
          }
        }

        lastError = error;
      }
    }

    if (lastError) {
      lastError.mediaRecorderAttempts = attempts;
      throw lastError;
    }

    throw new Error("No compatible MediaRecorder format was found.");
  }

  function shouldRetryRecorderStart(error) {
    if (!error || !error.name) {
      return false;
    }

    return ["NotSupportedError", "InvalidStateError", "AbortError"].indexOf(String(error.name)) !== -1;
  }

  async function createStartedWithRetry(stream, config, mode, elements, log, signal) {
    for (var attempt = 0; attempt < 2; attempt += 1) {
      if (signal && signal.aborted) { throw startError("AbortError", "Recording preparation cancelled."); }
      try {
        var started = createStartedMediaRecorder(stream, config, mode);
        if (typeof mode.relayoutLivePreview === "function") {
          mode.relayoutLivePreview(elements, [0, 300, 1000]);
        }
        return started;
      } catch (error) {
        if (attempt > 0 || !shouldRetryRecorderStart(error)) { throw error; }
        if (typeof log === "function") { log("warn", config, "Recorder start failed; retrying after checking devices."); }
        await wait(250, signal);
        await waitForDevicesReady(stream, config.variant === "videorecording", elements, signal);
      }
    }
  }

  function isVideoConstraintFallbackCandidate(error) {
    if (!error || !error.name) {
      return false;
    }

    return [
      "OverconstrainedError",
      "ConstraintNotSatisfiedError",
      "TypeError",
      "AbortError",
    ].indexOf(String(error.name)) !== -1;
  }

  /**
   * Microphone constraints of the question's quality preset. Audio High turns
   * the browser processing off: acoustic voice analysis measures exactly what
   * echo cancellation, noise suppression and gain control change.
   */
  function audioConstraints(config) {
    var audio = config.media.audio;
    return {
      channelCount: audio.channelCount,
      sampleRate: audio.sampleRateHz,
      echoCancellation: Boolean(audio.echoCancellation),
      noiseSuppression: Boolean(audio.noiseSuppression),
      autoGainControl: Boolean(audio.autoGainControl),
    };
  }

  function audioBitsPerSecond(config) {
    return config.media.audio.bitsPerSecond || 48000;
  }

  /**
   * What the devices really deliver (browsers treat constraints as wishes),
   * stored with the recording so researchers can judge its use for analysis.
   */
  function describeCapture(stream, config) {
    var capture = { preset: config.quality || "standard" };
    var audioTrack = stream && stream.getAudioTracks ? stream.getAudioTracks()[0] : null;
    var videoTrack = stream && stream.getVideoTracks ? stream.getVideoTracks()[0] : null;
    var audio = audioTrack && audioTrack.getSettings ? audioTrack.getSettings() : {};
    var video = videoTrack && videoTrack.getSettings ? videoTrack.getSettings() : {};
    ["sampleRate", "channelCount", "echoCancellation", "noiseSuppression", "autoGainControl"].forEach(function (key) {
      if (audio[key] !== undefined) { capture[key] = audio[key]; }
    });
    ["width", "height", "frameRate"].forEach(function (key) {
      if (video[key] !== undefined) { capture[key] = video[key]; }
    });
    return capture;
  }

  var AUDIO_MODE = Object.freeze({
    variant: "audiorecording",
    requestedAccessKey: "status_request_audio_permission",
    permissionDeniedKey: "status_audio_permission_denied",
    previewPlaceholderKey: "preview_placeholder_audio",
    getDefaultMimeTypes: function () {
      return [
        "audio/webm;codecs=opus",
        "audio/ogg;codecs=opus",
        "audio/mp4",
        "audio/webm",
        "audio/ogg",
      ];
    },
    getMediaConstraints: function (config) {
      return {
        audio: audioConstraints(config),
        video: false,
      };
    },
    getRecorderOptions: function (config, mimeType) {
      var options = { audioBitsPerSecond: audioBitsPerSecond(config) };

      if (mimeType) {
        options.mimeType = mimeType;
      }

      return options;
    },
    attachLivePreview: function () {},
    clearLivePreview: function () {},
    bindRecordedPreview: function (elements, objectUrl) {
      if (!elements.audioPreview) {
        return;
      }

      // Apply before assigning src, so no browser starts loading the take early.
      elements.audioPreview.preload = "none";
      elements.audioPreview.srcObject = null;
      elements.audioPreview.src = objectUrl;
      elements.audioPreview.hidden = false;

      if (elements.previewPlaceholder) {
        elements.previewPlaceholder.hidden = true;
      }
    },
    clearRecordedPreview: function (elements) {
      if (!elements.audioPreview) {
        return;
      }

      elements.audioPreview.pause();
      elements.audioPreview.removeAttribute("src");
      elements.audioPreview.load();
      elements.audioPreview.hidden = true;
    },
    playPreview: function (elements) {
      return elements.audioPreview
        ? elements.audioPreview.play()
        : Promise.reject(new Error("Audio preview element not found."));
    },
    pausePreview: function (elements) {
      if (elements.audioPreview) {
        elements.audioPreview.pause();
      }
    },
    previewElement: function (elements) {
      return elements.audioPreview;
    },
  });

  var VIDEO_MODE = Object.freeze({
    variant: "videorecording",
    requestedAccessKey: "status_request_video_permission",
    permissionDeniedKey: "status_video_permission_denied",
    previewPlaceholderKey: "preview_placeholder_video",
    getDefaultMimeTypes: function () {
      return [
        "video/webm;codecs=vp9,opus",
        "video/webm;codecs=vp8,opus",
        "video/mp4",
        "video/webm",
      ];
    },
    getMediaConstraints: function (config) {
      return {
        audio: audioConstraints(config),
        video: {
          width: { ideal: config.media.video.width },
          height: { ideal: config.media.video.height },
          frameRate: { ideal: config.media.video.frameRate },
          facingMode: "user",
        },
      };
    },
    getRecorderOptions: function (config, mimeType) {
      var options = {
        audioBitsPerSecond: audioBitsPerSecond(config),
        videoBitsPerSecond:
          config.media.video.videoBitsPerSecond || config.media.video.videoBitrateKbps * 1000,
      };

      if (mimeType) {
        options.mimeType = mimeType;
      }

      return options;
    },
    attachLivePreview: function (elements, stream) {
      if (!elements.videoLive) {
        return;
      }

      if (elements.previewPlaceholder) {
        elements.previewPlaceholder.hidden = true;
      }

      elements.videoLive.srcObject = stream;
      elements.videoLive.hidden = false;
      this.followCameraShape(elements);
    },
    /*
     * The video box takes the camera's shape (portrait on phones) from the
     * live element and keeps it after Finish: the recorded take has the same
     * shape, and its own size is only 300 x 150 until it loads, so measuring
     * it would make the box jump (issue #2).
     */
    followCameraShape: function (elements) {
      var live = elements.videoLive;
      var box = elements.preview;
      if (!live || !box || live.hasAttribute("data-mrq-follows-shape")) {
        return;
      }
      var self = this;
      var update = function () {
        if (live.videoWidth > 0 && live.videoHeight > 0) {
          box.style.setProperty("--mrq-video-ratio", (live.videoWidth / live.videoHeight).toFixed(4));
        }
        self.relayoutLivePreview(elements, [0]);
      };
      // Listen once per element; the element lives as long as the recorder.
      live.setAttribute("data-mrq-follows-shape", "");
      live.addEventListener("loadedmetadata", update);
      // Fires when the phone is turned and the camera changes orientation.
      live.addEventListener("resize", update);
      update();
    },
    /*
     * iOS Safari keeps drawing the camera at its old size when the stream
     * changes size, which happens when recording starts: the picture became
     * small inside its box until the phone was turned. Taking the element out
     * of the layout for one frame makes Safari lay it out again.
     */
    relayoutLivePreview: function (elements, delaysMs) {
      var live = elements.videoLive;
      if (!live) {
        return;
      }
      (delaysMs || [0]).forEach(function (delay) {
        window.setTimeout(function () {
          if (live.hidden || !live.srcObject) {
            return;
          }
          live.style.display = "none";
          void live.offsetHeight;
          window.requestAnimationFrame(function () {
            live.style.display = "";
          });
        }, delay);
      });
    },
    clearLivePreview: function (elements) {
      if (!elements.videoLive) {
        return;
      }

      elements.videoLive.pause();
      elements.videoLive.srcObject = null;
      elements.videoLive.hidden = true;
    },
    bindRecordedPreview: function (elements, objectUrl) {
      if (!elements.videoRecorded) {
        return;
      }

      if (elements.previewPlaceholder) {
        elements.previewPlaceholder.hidden = true;
      }

      elements.videoRecorded.preload = "none";
      elements.videoRecorded.srcObject = null;
      elements.videoRecorded.src = objectUrl;
      elements.videoRecorded.hidden = false;
    },
    clearRecordedPreview: function (elements) {
      if (!elements.videoRecorded) {
        return;
      }

      elements.videoRecorded.pause();
      elements.videoRecorded.removeAttribute("src");
      elements.videoRecorded.load();
      elements.videoRecorded.hidden = true;
    },
    playPreview: function (elements) {
      return elements.videoRecorded
        ? elements.videoRecorded.play()
        : Promise.reject(new Error("Video preview element not found."));
    },
    pausePreview: function (elements) {
      if (elements.videoRecorded) {
        elements.videoRecorded.pause();
      }
    },
    previewElement: function (elements) {
      return elements.videoRecorded;
    },
  });

  function selectMode(config) {
    return config.variant === "videorecording" ? VIDEO_MODE : AUDIO_MODE;
  }

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.Recorder = Object.freeze({
    createStartedWithRetry: createStartedWithRetry,
    prepare: prepare,
    getMimeExtension: getMimeExtension,
    describeCapture: describeCapture,
    isVideoConstraintFallbackCandidate: isVideoConstraintFallbackCandidate,
    selectMode: selectMode,
  });
})();
