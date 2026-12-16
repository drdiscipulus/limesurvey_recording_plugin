// SPDX-License-Identifier: GPL-3.0-only

// Microphone level meter and no-sound warnings.
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
  answerConfirm,
} = require("./support/recorder-fixture");

for (const variant of ["audiorecording", "videorecording"]) {
  test(`${variant}: level meter shows input and a silent take warns but can still be saved`, async ({ page }) => {
    await routeUpload(page, async () => ({ body: { success: true, file_reference: "rec_silent_take_01", file_name: "s.webm", mime_type: "audio/webm", file_size: 10 } }));
    await loadFixture(page, variant, { mediaMocks: { audioLevel: 0 } });
    const meter = page.locator(".mrq__level");
    const warning = page.locator(".mrq__notice--sound");
    await page.getByRole("button", { name: "Start", exact: true }).click();
    await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
    await expect(meter).toBeVisible();
    await expect(meter).toContainText("Microphone");
    await expect(meter.locator(".mrq__level-bar")).toHaveAttribute("style", /width: 0%/);
    // Live hint after five seconds without sound; it clears when sound arrives.
    await expect(warning).toHaveText(/We cannot hear anything/, { timeout: 8000 });
    await page.evaluate(() => { window.__audioLevel = 0.5; });
    await expect(warning).toBeHidden();
    await expect(meter.locator(".mrq__level-bar")).not.toHaveAttribute("style", /width: 0%/);
    await page.evaluate(() => { window.__audioLevel = 0; });
    await page.getByRole("button", { name: "Finish", exact: true }).click();
    // The take contained sound, so no review warning.
    await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "stopped");
    await expect(warning).toBeHidden();
    await expect(meter).toBeHidden();

    await page.getByRole("button", { name: "Discard", exact: true }).click();

    await answerConfirm(page, "yes");
    await page.getByRole("button", { name: "Start", exact: true }).click();
    await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
    await page.getByRole("button", { name: "Finish", exact: true }).click();
    await expect(warning).toHaveText(/No sound was detected in your recording/);
    await expect(page.getByRole("button", { name: "Save", exact: true })).toBeEnabled();
    await page.getByRole("button", { name: "Save", exact: true }).click();
    await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
    await expect(warning).toBeHidden();
  });
}

test("an unmeasurable input never produces a sound warning", async ({ page }) => {
  await loadFixture(page, "audiorecording");
  await page.getByRole("button", { name: "Start", exact: true }).click();
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  await page.waitForTimeout(300);
  await expect(page.locator(".mrq__level")).toBeHidden();
  await page.getByRole("button", { name: "Finish", exact: true }).click();
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "stopped");
  await expect(page.locator(".mrq__notice--sound")).toHaveCount(0);
});

test("German sound warnings are translated", async ({ page }) => {
  await loadFixture(page, "audiorecording", { mediaMocks: { audioLevel: 0 } });
  await page.evaluate(() => Object.values(window.MediaRecordingQuestion.controllers)[0].applyLanguage("de"));
  await page.locator('[data-mrq-action="start"]').click();
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  await expect(page.locator(".mrq__level")).toContainText("Mikrofon");
  await page.locator('[data-mrq-action="stop"]').click();
  await expect(page.locator(".mrq__notice--sound")).toHaveText(/In Ihrer Aufnahme war kein Ton zu hören/);
});
