// SPDX-License-Identifier: GPL-3.0-only

(function () {
  "use strict";

  /**
   * @typedef {{surveyId: number|string, questionId: number|string,
   *   upload?: {responseSubject?: string}}} RecoveryConfig
   * @typedef {{baseFileReference: string, newFileReference: string}} Replacement
   * Storage contains references only, never recording bytes or identity secrets.
   * @param {function(): RecoveryConfig} getConfig Reads the latest bootstrap config.
   * @param {function(string): boolean} isValidFileReference Existing reference contract.
   * @param {function(): Storage} [getStorage] Lazy access also catches blocked storage.
   */
  function RecoveryStore(getConfig, isValidFileReference, getStorage) {
    this.getConfig = getConfig;
    this.isValidFileReference = isValidFileReference;
    this.getStorage = getStorage || function () { return window.sessionStorage; };
  }

  // Same-tab recovery is scoped to the opaque response subject issued by the
  // server. If no subject is available, recovery is disabled instead of risking
  // leakage between two responses that reuse a browser tab.
  RecoveryStore.prototype.hasDirtyAttemptMarker = function () {
    var key = this.getDirtyAttemptStorageKey();

    if (!key) {
      return false;
    }

    try {
      return this.getStorage().getItem(key) === "1";
    } catch (error) {
      return false;
    }
  };

  RecoveryStore.prototype.setDirtyAttemptMarker = function () {
    var key = this.getDirtyAttemptStorageKey();

    if (!key) {
      return;
    }

    try {
      this.getStorage().setItem(key, "1");
    } catch (error) {
      return;
    }
  };

  RecoveryStore.prototype.clearDirtyAttemptMarker = function () {
    var key = this.getDirtyAttemptStorageKey();

    if (!key) {
      return;
    }

    try {
      this.getStorage().removeItem(key);
    } catch (error) {
      return;
    }
  };

  RecoveryStore.prototype.getDirtyAttemptStorageKey = function () {
    var responseSubject = this.getResponseSubjectStorageSegment();

    if (!this.getConfig().surveyId || !this.getConfig().questionId || !responseSubject) {
      return "";
    }

    return [
      "mrq",
      "dirty",
      String(this.getConfig().surveyId),
      String(this.getConfig().questionId),
      responseSubject,
    ].join(":");
  };

  RecoveryStore.prototype.getPersistedFileReferenceStorageKey = function () {
    var responseSubject = this.getResponseSubjectStorageSegment();

    if (!this.getConfig().surveyId || !this.getConfig().questionId || !responseSubject) {
      return "";
    }

    return [
      "mrq",
      "file-ref",
      String(this.getConfig().surveyId),
      String(this.getConfig().questionId),
      responseSubject,
    ].join(":");
  };

  RecoveryStore.prototype.getPendingReplacementStorageKey = function () {
    var responseSubject = this.getResponseSubjectStorageSegment();

    if (!this.getConfig().surveyId || !this.getConfig().questionId || !responseSubject) {
      return "";
    }

    return [
      "mrq",
      "pending-replacement",
      String(this.getConfig().surveyId),
      String(this.getConfig().questionId),
      responseSubject,
    ].join(":");
  };

  RecoveryStore.prototype.getResponseSubjectStorageSegment = function () {
    var responseSubject = this.getConfig().upload && this.getConfig().upload.responseSubject;

    if (!responseSubject) {
      return "";
    }

    return encodeURIComponent(String(responseSubject).trim()).slice(0, 256);
  };

  RecoveryStore.prototype.getPersistedFileReference = function () {
    var key = this.getPersistedFileReferenceStorageKey();

    if (!key) {
      return "";
    }

    try {
      return String(this.getStorage().getItem(key) || "").trim();
    } catch (error) {
      return "";
    }
  };

  RecoveryStore.prototype.persistFileReference = function (fileReference) {
    var key = this.getPersistedFileReferenceStorageKey();

    if (!key || !fileReference) {
      return;
    }

    try {
      this.getStorage().setItem(key, String(fileReference));
    } catch (error) {
      return;
    }
  };

  RecoveryStore.prototype.clearPersistedFileReference = function () {
    var key = this.getPersistedFileReferenceStorageKey();

    if (!key) {
      return;
    }

    try {
      this.getStorage().removeItem(key);
    } catch (error) {
      return;
    }
  };

  RecoveryStore.prototype.markDeleted = function (reference) {
    var key = this.getPersistedFileReferenceStorageKey();
    if (!key || !this.isValidFileReference(reference)) { return; }
    try {
      this.getStorage().setItem(key + ":deleted:" + reference, "1");
    } catch (error) {
      // Storage full or blocked (private mode): recovery is a convenience,
      // so the deletion itself still counts.
    }
  };

  RecoveryStore.prototype.wasDeleted = function (reference) {
    var key = this.getPersistedFileReferenceStorageKey();
    if (!key || !reference) { return false; }
    try { return this.getStorage().getItem(key + ":deleted:" + reference) === "1"; } catch (error) { return false; }
  };

  RecoveryStore.prototype.getPendingReplacementRecovery = function () {
    var key = this.getPendingReplacementStorageKey();

    if (!key) {
      return null;
    }

    try {
      var stored = this.getStorage().getItem(key);

      if (!stored) {
        return null;
      }

      var pendingReplacement = JSON.parse(stored);
      var baseFileReference = String(
        (pendingReplacement && pendingReplacement.baseFileReference) || ""
      ).trim();
      var newFileReference = String(
        (pendingReplacement && pendingReplacement.newFileReference) || ""
      ).trim();

      if (
        !this.isValidFileReference(baseFileReference) ||
        !this.isValidFileReference(newFileReference) ||
        baseFileReference === newFileReference
      ) {
        this.getStorage().removeItem(key);
        return null;
      }

      return {
        baseFileReference: baseFileReference,
        newFileReference: newFileReference,
      };
    } catch (error) {
      // Malformed or unavailable session storage must never block the survey.
      try {
        this.getStorage().removeItem(key);
      } catch (storageError) {
        return null;
      }

      return null;
    }
  };

  RecoveryStore.prototype.persistPendingReplacementRecovery = function (
    baseFileReference,
    newFileReference
  ) {
    var key = this.getPendingReplacementStorageKey();
    var normalizedBase = String(baseFileReference || "").trim();
    var normalizedNew = String(newFileReference || "").trim();

    if (
      !key ||
      !this.isValidFileReference(normalizedBase) ||
      !this.isValidFileReference(normalizedNew) ||
      normalizedBase === normalizedNew
    ) {
      this.clearPendingReplacementRecovery();
      return;
    }

    var existing = this.getPendingReplacementRecovery();

    if (existing && existing.newFileReference === normalizedBase) {
      // Several replacements may happen before LimeSurvey receives a page
      // submission. Keep the original rendered base across the whole chain.
      normalizedBase = existing.baseFileReference;
    }

    try {
      this.getStorage().setItem(
        key,
        JSON.stringify({
          baseFileReference: normalizedBase,
          newFileReference: normalizedNew,
        })
      );
    } catch (error) {
      return;
    }
  };

  RecoveryStore.prototype.clearPendingReplacementRecovery = function () {
    var key = this.getPendingReplacementStorageKey();

    if (!key) {
      return;
    }

    try {
      this.getStorage().removeItem(key);
    } catch (error) {
      return;
    }
  };

  window.MediaRecordingRecoveryStore = RecoveryStore;
})();
