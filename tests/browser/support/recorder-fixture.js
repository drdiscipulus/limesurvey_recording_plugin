// SPDX-License-Identifier: GPL-3.0-only

/*
 * Shared fixture for the recorder browser tests: a page with recorder shell
 * markup, mocked devices and MediaRecorder, the plugin modules loaded in
 * AssetRegistry order, and helpers for routed uploads and common takes.
 */
const fs = require("node:fs");
const path = require("node:path");
const { expect } = require("@playwright/test");

const repoRoot = path.resolve(__dirname, "../../..");

const assetRoot = path.join(repoRoot, "plugin/MediaRecordingQuestion/assets/src");

const questionCss = path.join(assetRoot, "css/media-recording-question.css");
// Load the modules exactly as the plugin registers them.

const frontendScripts = Array.from(
  fs.readFileSync(path.join(repoRoot, "plugin/MediaRecordingQuestion/services/AssetRegistry.php"), "utf8")
    .match(/FRONTEND_SCRIPTS = array\(([\s\S]*?)\);/)[1]
    .matchAll(/'(js\/[^']+)'/g),
  (match) => path.join(assetRoot, match[1])
);

// The plugin's own recorder shell (views/recorder-shell.html), rendered with the
// same rules as RecorderShell.php, so tests exercise the markup respondents get.
const shellTemplate = fs.readFileSync(path.join(repoRoot, "plugin/MediaRecordingQuestion/views/recorder-shell.html"), "utf8")
  .replace(/^<!--[\s\S]*?-->\s*/, "");
const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (c) => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;"})[c]);

function recordingShellMarkup(variant = "audiorecording", options = {}) {
  const isVideo = variant === "videorecording";
  const media = isVideo ? "video" : "audio";
  const other = isVideo ? "audio" : "video";
  const questionId = String(options.questionId || (isVideo ? "102" : "101"));
  const tokens = {
    coreClass: "ls-answers answer-item text-item",
    media,
    variant,
    questionId,
    surveyId: "555",
    questionCode: options.questionCode || (isVideo ? "video_q" : "audio_q"),
    value: options.answerValue || "",
    required: options.required !== false ? "1" : "0",
    fieldName: `Q${questionId}`,
  };
  return shellTemplate
    .replace(new RegExp(`<!-- ${other} -->[\\s\\S]*?<!-- /${other} -->`, "g"), "")
    .split(`<!-- ${media} -->`).join("")
    .split(`<!-- /${media} -->`).join("")
    .replace(/\{\{([A-Za-z]+)\}\}/g, (match, name) => {
      if (!(name in tokens)) throw new Error(`Unknown recorder shell token ${name}`);
      return escapeHtml(tokens[name]);
    });
}

function recordingMarkup(variant = "audiorecording", options = {}) {
  return `
    <form id="survey-form">
      ${recordingShellMarkup(variant, options)}
      <button type="submit">Next</button>
    </form>
  `;
}

async function installMediaMocks(page, options = {}) {
  await page.evaluate((mockOptions) => {
    window.__submitted = false;
    window.__mediaRequests = [];
    window.__recorderStopCount = 0;
    window.__recorderStartCount = 0;
    window.__tracks = [];
    window.__framesReady = !mockOptions.delayFrames;

    window.HTMLMediaElement.prototype.play = async function () {};
    window.HTMLMediaElement.prototype.pause = function () {};
    // Mock recordings contain text, not encoded media. Do not let the native
    // decoder emit unrelated asynchronous errors in controller-only tests.
    Object.defineProperty(window.HTMLMediaElement.prototype, 'src', {
      configurable: true,
      get() { return this.__mockSource || ''; },
      set(value) { this.__mockSource = value; },
    });
    Object.defineProperty(window.HTMLMediaElement.prototype, 'srcObject', {
      configurable: true,
      get() { return this.__mockStream || null; },
      set(value) { this.__mockStream = value; },
    });
    const cameraSize = mockOptions.cameraSize || {width: 640, height: 480};
    // Live camera elements report the camera size; others the 300 x 150 an unloaded video has.
    const isLive = (element) => !!element.__mockStream;
    for (const [key, value] of Object.entries({readyState: 4})) {
      Object.defineProperty(window.HTMLVideoElement.prototype, key, {configurable: true, get: () => value});
    }
    Object.defineProperty(window.HTMLVideoElement.prototype, 'videoWidth', {configurable: true, get() { return isLive(this) ? cameraSize.width : 300; }});
    Object.defineProperty(window.HTMLVideoElement.prototype, 'videoHeight', {configurable: true, get() { return isLive(this) ? cameraSize.height : 150; }});
    window.HTMLVideoElement.prototype.requestVideoFrameCallback = function (callback) {
      return setTimeout(() => {
        if (window.__framesReady) { callback(performance.now(), {}); }
        else { this.requestVideoFrameCallback(callback); }
      }, 20);
    };
    window.HTMLVideoElement.prototype.cancelVideoFrameCallback = function (handle) { clearTimeout(handle); };

    Object.defineProperty(window.navigator, 'mediaDevices', {configurable:true, value: {
      getUserMedia: async (constraints) => {
        window.__mediaRequests.push(constraints);

        if (mockOptions.permissionErrorName) {
          throw new DOMException("Mock device access failure", mockOptions.permissionErrorName);
        }

        const stream = typeof MediaStream === 'function' ? new MediaStream() : {};
        // getSettings() answers with what was requested, like a cooperative device.
        const audio = constraints && typeof constraints.audio === "object" ? constraints.audio : {};
        const video = constraints && typeof constraints.video === "object" ? constraints.video : {};
        const ideal = (value) => (value && typeof value === "object" ? value.ideal : value);
        const audioTrack = { kind: "audio", readyState: "live", enabled: true, muted: !!mockOptions.mutedAudio, stop() { this.readyState = "ended"; },
          getSettings: () => ({ sampleRate: audio.sampleRate || 48000, channelCount: audio.channelCount || 1,
            echoCancellation: audio.echoCancellation !== false, noiseSuppression: audio.noiseSuppression !== false, autoGainControl: audio.autoGainControl !== false }) };
        const videoTrack = { kind: "video", readyState: "live", enabled: true, muted: false, stop() { this.readyState = "ended"; },
          getSettings: () => ({ width: ideal(video.width) || cameraSize.width, height: ideal(video.height) || cameraSize.height, frameRate: ideal(video.frameRate) || 30 }) };
        window.__tracks.push(audioTrack, videoTrack);

        stream.getTracks = () => [audioTrack, videoTrack];
        stream.getAudioTracks = () => [audioTrack];
        stream.getVideoTracks = () => [videoTrack];

        if (mockOptions.delayPermission) { await new Promise(resolve => { window.__grantPermission = resolve; }); }
        return stream;
      },
    }});

    class MockMediaRecorder extends EventTarget {
      constructor(stream, options = {}) {
        super();
        window.__recorderOptions = options;
        this.stream = stream;
        this.mimeType = options.mimeType || "audio/webm";
        this.state = "inactive";
      }

      static isTypeSupported() {
        return true;
      }

      start() {
        window.__recorderStartCount += 1;
        this.state = "recording";
      }

      pause() {
        this.state = "paused";
      }

      resume() {
        this.state = "recording";
      }

      stop() {
        if (this.state === "inactive") {
          return;
        }

        this.state = "inactive";
        window.__recorderStopCount += 1;
        const event = new Event("dataavailable");
        event.data = new Blob(
          [mockOptions.mediaPayload || "mock-media"],
          { type: this.mimeType || "audio/webm" }
        );
        this.dispatchEvent(event);
        this.dispatchEvent(new Event("stop"));
      }
    }

    window.MediaRecorder = mockOptions.unsupported ? undefined : MockMediaRecorder;

    // Deterministic input level for sound-check tests: every analyser buffer
    // holds window.__audioLevel (linear 0..1).
    if (mockOptions.audioLevel !== undefined) {
      window.__audioLevel = mockOptions.audioLevel;
      window.AudioContext = class {
        constructor() { this.state = "running"; }
        createMediaStreamSource() { return { connect() {}, disconnect() {} }; }
        createAnalyser() { return { fftSize: 2048, getFloatTimeDomainData(buffer) { buffer.fill(window.__audioLevel); } }; }
        resume() { return Promise.resolve(); }
        close() { this.state = "closed"; return Promise.resolve(); }
      };
    }
  }, options);
}

async function loadFixture(page, variant = "audiorecording", options = {}) {
  const isVideo = variant === "videorecording";
  const questionId = Number(options.questionId || (isVideo ? 102 : 101));
  const questionCode = options.questionCode || (isVideo ? "video_q" : "audio_q");
  const bootstrapConfig = {
    questionId,
    surveyId: 555,
    questionCode,
    variant,
    required: options.required !== false,
    allowReRecord: true,
    technicalCheck: options.technicalCheck || { enabled: false, minDurationSeconds: 3 },
    existingFileRef: options.answerValue || "",
    ui: { showStatus: true, showTimer: true, questionLanguage: options.language || "en" },
    constraints: {
      maxDurationSeconds: options.maxDurationSeconds || 120,
      minDurationSeconds: options.minDurationSeconds || 0,
      maxFileSizeMB: isVideo ? 50 : 10,
      maxFileSizeBytes: options.maxFileSizeBytes || (isVideo ? 52428800 : 10485760),
      allowedMimeTypes: [isVideo ? "video/webm" : "audio/webm"],
    },
    upload: {
      endpoint: "https://upload.test/api/v1/recordings",
      responseSubject: options.responseSubject || "subject-response-42",
      authToken: "signed-token",
      securityReady: options.securityReady !== false,
      configurationError: options.configurationError || "",
    },
    quality: options.quality || "standard",
    // Standard presets as QualityPresets.php sends them; tests may pass others.
    media: options.media || {
      audio: {
        preset: "standard", bitsPerSecond: 48000, channelCount: 1, sampleRateHz: 48000,
        echoCancellation: true, noiseSuppression: true, autoGainControl: true,
      },
      video: {
        preset: "standard", resolution: "360", width: 640, height: 360, frameRate: 24,
        videoBitrateKbps: 500, videoBitsPerSecond: 500000,
      },
    },
  };
  const bootstrapQueue = options.bootstrapQueue || [bootstrapConfig];
  const bodyMarkup = options.bodyMarkup || recordingMarkup(variant, {
    questionId,
    questionCode,
    answerValue: options.answerValue || "",
    required: options.required !== false,
  });

  await page.setContent(`
    <!doctype html>
    <html>
      <head><meta charset="utf-8" /></head>
      <body>
        ${bodyMarkup}
        <script>
          window.MediaRecordingQuestionBootstrap = ${JSON.stringify(bootstrapQueue)};
        </script>
      </body>
    </html>
  `);

  if (!options.realMedia) { await installMediaMocks(page, options.mediaMocks || {}); }
  // Most tests click as fast as a script can; the touch-safety tests pass
  // options.timing to keep the real delays (media-recording-touch-safety.js).
  await page.evaluate((timing) => { window.MediaRecordingQuestionTiming = timing; },
    options.timing || { armingDelayMs: 0, confirmDelayMs: 0 });
  await page.addStyleTag({ path: questionCss });
  for (const script of frontendScripts) {
    await page.addScriptTag({ path: script });
  }
  await page.evaluate(() => {
    const form = document.getElementById("survey-form");
    if (!form) {
      return;
    }

    form.addEventListener("submit", function (event) {
      if (!event.defaultPrevented) {
        event.preventDefault();
        window.__submitted = true;
      }
    });
  });
}

async function routeUpload(page, handler) {
  await page.route("https://upload.test/api/v1/recordings", async (route, request) => {
    const response = await handler(request);
    await route.fulfill({
      status: response.status || 201,
      headers: {
        "access-control-allow-origin": "*",
        "access-control-allow-headers": "Authorization, Content-Type, Accept, Idempotency-Key",
        "content-type": "application/json",
      },
      body: JSON.stringify(response.body),
    });
  });
}

// Text of an upload's multipart body, for checks on its field names and
// values. latin1 maps every byte to one character, so the binary file part
// cannot break the decoding.
function uploadBodyText(request) {
  return request.postDataBuffer().toString("latin1");
}

async function useSurveyOrigin(page) {
  await page.route("http://survey.test/", async (route) => {
    await route.fulfill({ status: 200, contentType: "text/html", body: "<!doctype html>" });
  });
  await page.goto("http://survey.test/");
}

async function recordTake(page, holdMs = 300) {
  await page.getByRole("button", { name: "Start", exact: true }).click();
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  await page.waitForTimeout(holdMs);
  await page.getByRole("button", { name: "Finish", exact: true }).click();
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "stopped");
}

/** The open in-page Discard/Delete confirmation (there is at most one). */
function confirmDialog(page) {
  return page.locator("dialog.mrq__confirm[open]");
}

/** Answer the in-page confirmation: "yes" confirms, "keep" cancels. */
async function answerConfirm(page, choice) {
  await confirmDialog(page).locator(`[data-mrq-confirm=${choice}]`).click();
  await expect(confirmDialog(page)).toHaveCount(0);
}

async function discardTake(page) {
  await page.getByRole("button", { name: "Discard", exact: true }).click();
  await answerConfirm(page, "yes");
  await expect(page.getByRole("button", { name: "Start", exact: true })).toBeVisible();
}

module.exports = {
  recordingShellMarkup,
  recordingMarkup,
  installMediaMocks,
  loadFixture,
  routeUpload,
  uploadBodyText,
  useSurveyOrigin,
  recordTake,
  discardTake,
  confirmDialog,
  answerConfirm,
};
