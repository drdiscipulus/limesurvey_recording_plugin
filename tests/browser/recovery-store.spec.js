// SPDX-License-Identifier: GPL-3.0-only

const path = require("node:path");
const { test, expect } = require("@playwright/test");

test("recovery tolerates blocked storage, corrupted JSON and changing response scope", async ({ page }) => {
  await page.addScriptTag({ path: path.resolve(__dirname, "../../plugin/MediaRecordingQuestion/assets/src/js/media-recording-recovery-store.js") });
  const result = await page.evaluate(() => {
    const values = new Map();
    const storage = {
      getItem: (key) => values.get(key) || null,
      setItem: (key, value) => values.set(key, value),
      removeItem: (key) => values.delete(key),
    };
    let config = { surveyId: 1, questionId: 2, upload: { responseSubject: "first" } };
    const valid = (value) => /^[A-Za-z0-9._:-]{1,255}$/.test(value);
    const store = new window.MediaRecordingRecoveryStore(() => config, valid, () => storage);
    values.set(store.getPendingReplacementStorageKey(), "{broken");
    const corrupt = store.getPendingReplacementRecovery();
    const removed = values.size === 0;
    store.persistPendingReplacementRecovery("ref_a", "ref_b");
    store.persistPendingReplacementRecovery("ref_b", "ref_c");
    const chain = store.getPendingReplacementRecovery();
    config = { ...config, upload: { responseSubject: "second" } };
    const separate = store.getPendingReplacementRecovery();
    config = { ...config, upload: {} };
    store.persistFileReference("ref_disabled");
    const disabled = store.getPersistedFileReference();
    const blocked = new window.MediaRecordingRecoveryStore(
      () => ({ surveyId: 1, questionId: 2, upload: { responseSubject: "x" } }),
      valid, () => { throw new Error("storage blocked"); }
    );
    blocked.setDirtyAttemptMarker();
    blocked.persistPendingReplacementRecovery("ref_a", "ref_b");
    return { corrupt, removed, chain, separate, disabled,
      blocked: [blocked.hasDirtyAttemptMarker(), blocked.getPersistedFileReference(), blocked.getPendingReplacementRecovery()] };
  });
  expect(result).toEqual({ corrupt: null, removed: true,
    chain: { baseFileReference: "ref_a", newFileReference: "ref_c" },
    separate: null, disabled: "", blocked: [false, "", null] });
});
