// SPDX-License-Identifier: GPL-3.0-only

/*
 * Question configuration for MediaRecordingQuestion.
 *
 * The plugin bootstrap payload is authoritative; data-mrq-* attributes on the
 * rendered shell fill gaps; built-in defaults fill the rest.
 */
(function () {
  "use strict";

  var I18n = window.MediaRecordingQuestion && window.MediaRecordingQuestion.I18n;
  if (!I18n) {
    throw new Error("MediaRecordingQuestion i18n must load before the config module.");
  }

  var DEFAULTS = Object.freeze({
    maxDurationSeconds: 120,
    maxFileSizeBytes: 50 * 1024 * 1024,
    showStatus: true,
    showTimer: true,
    allowReRecord: true,
    required: false,
    technicalCheck: Object.freeze({ enabled: false, minDurationSeconds: 3 }),
    // Audio Standard and Video Standard; the plugin sends the question's preset.
    audio: Object.freeze({
      preset: "standard", bitsPerSecond: 48000, channelCount: 1, sampleRateHz: 48000,
      echoCancellation: true, noiseSuppression: true, autoGainControl: true,
    }),
    video: Object.freeze({
      preset: "standard", width: 640, height: 360, frameRate: 24, videoBitrateKbps: 500, videoBitsPerSecond: 500000,
    }),
  });

  /** First value that is neither undefined, null nor "" (false and 0 count). */
  function pick() {
    for (var i = 0; i < arguments.length; i += 1) {
      if (arguments[i] !== undefined && arguments[i] !== null && arguments[i] !== "") {
        return arguments[i];
      }
    }
    return undefined;
  }

  function toBoolean(value, fallback) {
    if (value === undefined) {
      return fallback;
    }
    if (typeof value === "boolean") {
      return value;
    }
    if (typeof value === "number") {
      return value !== 0;
    }
    return ["1", "true", "yes", "y", "on"].indexOf(String(value).toLowerCase()) !== -1;
  }

  function toInteger(value, fallback) {
    var parsed = Number.parseInt(value, 10);
    return Number.isFinite(parsed) ? parsed : fallback;
  }

  /** Split a comma list without breaking MIME parameters such as "codecs=vp8,opus". */
  function toMimeTypeList(value) {
    if (!value) {
      return [];
    }
    if (Array.isArray(value)) {
      return value.filter(Boolean);
    }
    return String(value).split(",").map(function (entry) {
      return entry.trim();
    }).filter(Boolean).reduce(function (mimeTypes, entry) {
      if (entry.indexOf("/") !== -1 || mimeTypes.length === 0) {
        mimeTypes.push(entry);
      } else {
        mimeTypes[mimeTypes.length - 1] += "," + entry;
      }
      return mimeTypes;
    }, []);
  }

  function merge(domConfig, bootstrapConfig) {
    var dom = domConfig || {};
    var boot = bootstrapConfig || {};
    var ui = boot.ui || {};
    var constraints = boot.constraints || {};
    var upload = boot.upload || {};
    var media = boot.media || {};
    var language = I18n.normalizeLanguage(
      pick(ui.questionLanguage, ui.defaultLanguage, dom.questionLanguage, dom.defaultLanguage, "en")
    );

    return {
      questionId: toInteger(pick(boot.questionId, dom.questionId), null),
      surveyId: toInteger(pick(boot.surveyId, dom.surveyId), null),
      questionCode: pick(boot.questionCode, dom.questionCode, ""),
      variant: pick(boot.variant, dom.variant, ""),
      quality: pick(boot.quality, "standard"),
      required: toBoolean(pick(boot.required, dom.required), DEFAULTS.required),
      technicalCheck: Object.assign({}, DEFAULTS.technicalCheck, boot.technicalCheck),
      allowReRecord: toBoolean(pick(boot.allowReRecord, dom.allowRerecord), DEFAULTS.allowReRecord),
      existingFileRef: pick(boot.existingFileRef, dom.existingFileRef, ""),
      showStatus: toBoolean(pick(ui.showStatus, dom.showStatus), DEFAULTS.showStatus),
      showTimer: toBoolean(pick(ui.showTimer, dom.showTimer), DEFAULTS.showTimer),
      questionLanguage: language,
      defaultLanguage: language,
      constraints: {
        maxDurationSeconds: toInteger(
          pick(constraints.maxDurationSeconds, dom.maxDurationSeconds), DEFAULTS.maxDurationSeconds
        ),
        maxFileSizeMB: toInteger(
          pick(constraints.maxFileSizeMB, dom.maxFileSizeMb), Math.round(DEFAULTS.maxFileSizeBytes / (1024 * 1024))
        ),
        maxFileSizeBytes: toInteger(pick(constraints.maxFileSizeBytes, dom.maxFileSizeBytes), DEFAULTS.maxFileSizeBytes),
        minDurationSeconds: Math.max(0, toInteger(constraints.minDurationSeconds, 0)),
        allowedMimeTypes: toMimeTypeList(pick(constraints.allowedMimeTypes, dom.allowedMimeTypes)),
      },
      media: {
        audio: Object.assign({}, DEFAULTS.audio, media.audio),
        video: Object.assign({}, DEFAULTS.video, media.video),
      },
      upload: {
        endpoint: pick(upload.endpoint, ""),
        responseSubject: pick(upload.responseSubject, dom.responseSubject, ""),
        authToken: pick(upload.authToken, ""),
        securityReady: toBoolean(pick(upload.securityReady), true),
        configurationError: pick(upload.configurationError, ""),
      },
    };
  }

  /** Accepts saved answers and recovery values; the server validates ownership. */
  function isValidFileReference(value) {
    return /^[A-Za-z0-9._:-]{1,255}$/.test(String(value || "").trim());
  }

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  window.MediaRecordingQuestion.Config = Object.freeze({
    merge: merge,
    isValidFileReference: isValidFileReference,
  });
})();
