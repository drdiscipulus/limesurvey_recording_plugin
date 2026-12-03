// SPDX-License-Identifier: GPL-3.0-only

// Technical-check questions and the end-study screen-out.
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
  recordTake,
  discardTake,
} = require("./support/recorder-fixture");

const CHECK = { enabled: true, minDurationSeconds: 1 };

test("technical check refuses silent takes and offers ending the study only after repeated silence", async ({ page }) => {
  await loadFixture(page, "audiorecording", { technicalCheck: CHECK, mediaMocks: { audioLevel: 0 } });
  const panel = page.locator(".mrq__check-failure");
  await recordTake(page, 1200);
  await expect(page.locator(".mrq__notice--sound")).toHaveText(/We could not hear any sound in your test recording/);
  await expect(page.getByRole("button", { name: "Save", exact: true })).toBeHidden();
  await expect(panel).toHaveCount(0);

  await discardTake(page);
  await recordTake(page, 1200);
  await expect(panel).toBeVisible();
  await expect(panel).toContainText("There seems to be a technical problem");
  page.once("dialog", (dialog) => { expect(dialog.message()).toContain("The study will now end"); dialog.accept(); });
  await page.getByRole("button", { name: "End study", exact: true }).click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("TECHFAIL:NO_SOUND");
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(true);
});

test("technical check rejects a too-short take and passes a valid one", async ({ page }) => {
  await routeUpload(page, async () => ({ body: { success: true, file_reference: "rec_check_passed_01", file_name: "c.webm", mime_type: "audio/webm", file_size: 10 } }));
  await loadFixture(page, "audiorecording", { technicalCheck: { enabled: true, minDurationSeconds: 2 }, mediaMocks: { audioLevel: 0.5 } });
  await recordTake(page, 200);
  await expect(page.locator(".mrq__notice--sound")).toHaveText("Your test recording is too short. Please discard it and speak for at least 2 seconds.");
  await expect(page.getByRole("button", { name: "Save", exact: true })).toBeHidden();
  await discardTake(page);
  await recordTake(page, 2300);
  await expect(page.locator(".mrq__notice--sound")).toBeHidden();
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Technical check passed. You can continue.");
  await expect(page.locator(".mrq__check-failure")).toHaveCount(0);
});

test("technical check offers ending the study at once for unsupported browsers and rejected media", async ({ page }) => {
  await loadFixture(page, "audiorecording", { technicalCheck: CHECK, mediaMocks: { unsupported: true } });
  await expect(page.locator(".mrq__check-failure")).toBeVisible();

  await routeUpload(page, async () => ({ status: 422, body: { success: false, error_code: "INVALID_MEDIA" } }));
  await loadFixture(page, "audiorecording", { technicalCheck: CHECK, mediaMocks: { audioLevel: 0.5 } });
  await recordTake(page, 1200);
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator(".mrq__check-failure")).toBeVisible();
  page.once("dialog", (dialog) => dialog.accept());
  await page.getByRole("button", { name: "End study", exact: true }).click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("TECHFAIL:UPLOAD_REJECTED");
});

test("denied microphone access and ordinary questions never offer ending the study", async ({ page }) => {
  await loadFixture(page, "audiorecording", { technicalCheck: CHECK, mediaMocks: { permissionErrorName: "NotAllowedError" } });
  for (let attempt = 0; attempt < 3; attempt += 1) {
    await page.getByRole("button", { name: "Start", exact: true }).click();
    await expect(page.locator("[data-mrq-status]")).toHaveText("Microphone access was denied.");
  }
  await expect(page.locator(".mrq__check-failure")).toHaveCount(0);

  await routeUpload(page, async () => ({ status: 422, body: { success: false, error_code: "INVALID_MEDIA" } }));
  await loadFixture(page, "audiorecording", { mediaMocks: { audioLevel: 0 } });
  for (let attempt = 0; attempt < 2; attempt += 1) {
    await recordTake(page, 300);
    await page.getByRole("button", { name: "Save", exact: true }).click();
    await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "upload_error");
    await discardTake(page);
  }
  await expect(page.locator(".mrq__check-failure")).toHaveCount(0);
});

test("German technical-check texts are translated", async ({ page }) => {
  await loadFixture(page, "audiorecording", { technicalCheck: CHECK, language: "de", mediaMocks: { unsupported: true } });
  await expect(page.locator(".mrq__check-failure")).toContainText("Es scheint ein technisches Problem");
  await expect(page.getByRole("button", { name: "Studie beenden", exact: true })).toBeVisible();
});
