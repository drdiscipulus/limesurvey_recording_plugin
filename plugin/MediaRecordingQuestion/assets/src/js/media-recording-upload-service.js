// SPDX-License-Identifier: GPL-3.0-only

/*
 * MediaRecordingQuestion upload client.
 *
 * Survey, question, media, and respondent context belongs in the signed grant.
 * Keeping that context out of browser-built form fields prevents a respondent
 * from changing where a recording is stored by editing the page.
 */
(function () {
  "use strict";

  function isTruthy(value) {
    if (typeof value === "boolean") {
      return value;
    }

    if (typeof value === "number") {
      return value !== 0;
    }

    return ["1", "true", "yes", "y", "on"].indexOf(String(value).toLowerCase()) !== -1;
  }

  function normalizeString(value) {
    if (value === undefined || value === null) {
      return "";
    }

    return String(value).trim();
  }

  function normalizeInteger(value, fallback) {
    var parsed = Number.parseInt(value, 10);
    return Number.isFinite(parsed) ? parsed : fallback;
  }

  // The controller chooses respondent text and recovery actions from the
  // server's stable error_code and HTTP status, never from English messages.
  function uploadError(message, code, status) {
    var error = new Error(message);
    error.uploadErrorCode = code || "";
    error.httpStatus = status || 0;
    return error;
  }

  // A phone that loses its connection can leave a request open for many
  // minutes. An upload gets a minute (the server's media check included) plus
  // the time its size needs at 30 KB/s; after that it counts as interrupted.
  // Sending the same take again is safe, the service stores it only once.
  var BASE_TIME_LIMIT_MS = 60000;
  var SLOWEST_BYTES_PER_MS = 30;

  function timeLimitMs(bytes) {
    return BASE_TIME_LIMIT_MS + Math.ceil((bytes || 0) / SLOWEST_BYTES_PER_MS);
  }

  /**
   * Run request(signal); the signal aborts it when the browser goes offline
   * or the time is up.
   */
  async function withinTimeLimit(limitMs, request) {
    var control = new AbortController();
    var abort = function () { control.abort(); };
    var timer = window.setTimeout(abort, limitMs);
    window.addEventListener("offline", abort);
    try {
      return await request(control.signal);
    } finally {
      window.clearTimeout(timer);
      window.removeEventListener("offline", abort);
    }
  }

  function MediaRecordingUploadService(options) {
    options = options || {};
    this.endpoint = normalizeString(options.endpoint || "");
    this.fetchImpl = options.fetchImpl || window.fetch.bind(window);
  }

  MediaRecordingUploadService.prototype.setEndpoint = function (endpoint) {
    this.endpoint = normalizeString(endpoint);
  };

  MediaRecordingUploadService.prototype.validatePreparedUpload = function (preparedUpload) {
    if (!preparedUpload || !preparedUpload.blob) {
      throw new Error("Upload failed. No recording is available for upload.");
    }

    if (!normalizeString(preparedUpload.attemptId)) {
      throw new Error("Upload failed. The upload attempt identifier is missing.");
    }
  };

  MediaRecordingUploadService.prototype.buildRequestBody = function (preparedUpload) {
    var formData = new FormData();
    var fileName = normalizeString(preparedUpload.fileName) || "recording.webm";
    var previousFileReference = normalizeString(preparedUpload.previousFileReference);

    formData.append("file", preparedUpload.blob, fileName);
    formData.append(
      "duration_ms",
      String(Math.max(1, normalizeInteger(preparedUpload.durationMs, 1)))
    );

    if (previousFileReference) {
      formData.append("previous_file_reference", previousFileReference);
    }
    if (preparedUpload.capture && typeof preparedUpload.capture === "object") {
      // Informational: what the devices delivered; the service keeps known keys only.
      formData.append("capture", JSON.stringify(preparedUpload.capture));
    }

    return formData;
  };

  MediaRecordingUploadService.prototype.validateResponse = function (data) {
    if (!data || typeof data !== "object") {
      throw new Error("Upload failed. The server returned an invalid response.");
    }

    if (!isTruthy(data.success)) {
      throw new Error(
        normalizeString(data.message) || "Upload failed. The server reported an error."
      );
    }

    if (!normalizeString(data.file_reference)) {
      throw new Error("Upload failed. No file reference was returned.");
    }

    if (!normalizeString(data.file_name)) {
      throw new Error("Upload failed. No file name was returned.");
    }

    if (!normalizeString(data.mime_type)) {
      throw new Error("Upload failed. No MIME type was returned.");
    }

    if (!Number.isFinite(Number(data.file_size))) {
      throw new Error("Upload failed. No file size was returned.");
    }

    return {
      success: true,
      file_reference: normalizeString(data.file_reference),
      file_name: normalizeString(data.file_name),
      mime_type: normalizeString(data.mime_type),
      file_size: Number(data.file_size),
      created_at: normalizeString(data.created_at),
      replaces_file_reference: normalizeString(data.replaces_file_reference),
      raw: data,
    };
  };

  MediaRecordingUploadService.prototype.upload = async function (controller) {
    if (!this.endpoint) {
      throw new Error("Upload failed. No upload endpoint is configured.");
    }

    var uploadConfig = controller.config.upload || {};

    if (uploadConfig.securityReady === false) {
      throw new Error(
        normalizeString(uploadConfig.configurationError) ||
          "Recording uploads are temporarily unavailable."
      );
    }

    var authToken = normalizeString(uploadConfig.authToken);

    if (!authToken) {
      throw new Error("Upload failed. Upload authorization is unavailable.");
    }

    var preparedUpload = controller.getPreparedUploadPayload();
    this.validatePreparedUpload(preparedUpload);

    var attemptId = normalizeString(preparedUpload.attemptId);
    var requestBody = this.buildRequestBody(preparedUpload);
    var self = this;
    var response;
    var responseText;
    try {
      await withinTimeLimit(timeLimitMs(preparedUpload.blob.size), async function (signal) {
        response = await self.fetchImpl(self.endpoint, {
          method: "POST",
          body: requestBody,
          // The upload service uses its own bearer grant and never needs the
          // LimeSurvey session cookie, even when both share an origin.
          credentials: "omit",
          signal: signal,
          headers: {
            Accept: "application/json",
            Authorization: "Bearer " + authToken,
            "Idempotency-Key": attemptId,
          },
        });
        responseText = await response.text();
      });
    } catch (error) {
      throw uploadError("Upload failed. The upload service could not be reached.", "NETWORK", 0);
    }
    var responseData = null;

    try {
      responseData = responseText ? JSON.parse(responseText) : null;
    } catch (error) {
      // Proxies and rate limiters may answer errors with HTML or plain text.
      if (response.ok) {
        throw new Error("Upload failed. The server returned invalid JSON.");
      }
    }

    if (!response.ok) {
      throw uploadError(
        normalizeString(responseData && responseData.message) ||
          "Upload failed with HTTP status " + response.status + ".",
        normalizeString(responseData && responseData.error_code),
        response.status
      );
    }

    return this.validateResponse(responseData);
  };

  // Respondent guidance per upload-service error_code. Retrying the same Blob
  // cannot fix rejected media, oversize files or an expired grant.
  var ERROR_RULES = Object.freeze({
    INVALID_MEDIA: { key: "upload_error_media", retryable: false },
    UNSUPPORTED_MEDIA_TYPE: { key: "upload_error_media", retryable: false },
    FILE_TOO_LARGE: { key: "upload_error_too_large", retryable: false },
    UPLOAD_GRANT_EXPIRED: { key: "upload_error_expired", retryable: false },
    // The page's grant allows a number of uploads; a reload brings a new grant.
    GRANT_UPLOAD_LIMIT: { key: "upload_error_limit", retryable: false },
    // Below the hard free-space reserve; space may be freed while the page stays open.
    INSUFFICIENT_STORAGE: { key: "upload_error_storage_full", retryable: true },
    NETWORK: { key: "upload_error_network", retryable: true },
  });

  // Client-side failures carry no error code; map their fixed messages.
  var CLIENT_MESSAGE_KEYS = Object.freeze({
    "Upload failed. Upload service is unavailable.": "upload_service_unavailable",
    "Upload failed. No recording is available for upload.": "upload_no_recording_available",
    "Upload failed. No upload endpoint is configured.": "upload_no_endpoint",
    "Upload failed. The server returned invalid JSON.": "upload_invalid_json",
    "Upload failed. The server returned an invalid response.": "upload_invalid_response",
    "Upload failed. The server reported an error.": "upload_server_error",
    "Upload failed. No file reference was returned.": "upload_missing_file_reference",
    "Upload failed. No file name was returned.": "upload_missing_file_name",
    "Upload failed. No MIME type was returned.": "upload_missing_mime_type",
    "Upload failed. No file size was returned.": "upload_missing_file_size",
    "Upload failed. The upload attempt identifier is missing.": "upload_missing_attempt_id",
    "Upload failed. Upload authorization is unavailable.": "upload_missing_authorization",
    "Recording uploads are temporarily unavailable. Please contact the survey administrator.": "upload_configuration_error",
    "Upload failed.": "upload_failed",
  });

  function resolveErrorRule(code, status) {
    if (ERROR_RULES[code]) {
      return ERROR_RULES[code];
    }
    if (status === 413) {
      return ERROR_RULES.FILE_TOO_LARGE;
    }
    if (status === 401) {
      return ERROR_RULES.UPLOAD_GRANT_EXPIRED;
    }
    if (status === 409) {
      // The saved answer changed meanwhile, for example in a second tab.
      return { key: "upload_error_outdated", retryable: false };
    }
    if (status === 429) {
      return { key: "upload_error_rate_limited", retryable: true };
    }
    return { key: status >= 500 ? "upload_error_server" : "upload_error_technical", retryable: true };
  }

  /**
   * Respondent text for an upload failure. Server and network failures carry
   * a code that is shown so screenshots can be matched to server logs.
   *
   * @return {{text: string, retryable: boolean, code: string}}
   */
  function describeError(error, translate) {
    var code = error && error.uploadErrorCode ? String(error.uploadErrorCode) : "";
    var status = error && error.httpStatus ? Number(error.httpStatus) : 0;

    if (!code && !status) {
      var message = error && error.message ? error.message : "Upload failed.";
      return {
        text: CLIENT_MESSAGE_KEYS[message] ? translate(CLIENT_MESSAGE_KEYS[message]) : message,
        retryable: true,
        code: "",
      };
    }

    var rule = resolveErrorRule(code, status);
    var shownCode = code || "HTTP " + status;
    return {
      text: translate(rule.key) + " " + translate("upload_error_code", { code: shownCode }),
      retryable: rule.retryable,
      code: shownCode,
    };
  }

  window.MediaRecordingQuestion = window.MediaRecordingQuestion || {};
  MediaRecordingUploadService.prototype.deleteRecording = async function (controller, reference) {
    var config = controller.config.upload || {};
    if (!this.endpoint || !config.authToken || config.securityReady === false) {
      throw new Error("Deletion authorization unavailable.");
    }
    var body = new FormData();
    body.append("file_reference", reference);
    var self = this;
    var response;
    var data;
    await withinTimeLimit(BASE_TIME_LIMIT_MS, async function (signal) {
      response = await self.fetchImpl(self.endpoint.replace(/\/$/, "") + "/delete", {
        method: "POST",
        credentials: "omit",
        signal: signal,
        headers: { Accept: "application/json", Authorization: "Bearer " + config.authToken },
        body: body,
      });
      data = await response.json();
    });
    if (!response.ok || !data || data.success !== true || data.deleted !== true || data.file_reference !== reference) {
      throw new Error("Deletion failed.");
    }
  };

  MediaRecordingUploadService.describeError = describeError;
  window.MediaRecordingQuestion.UploadService = MediaRecordingUploadService;
})();
