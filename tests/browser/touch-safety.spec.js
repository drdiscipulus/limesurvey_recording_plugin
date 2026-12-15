// SPDX-License-Identifier: GPL-3.0-only

/*
 * Touch-screen safety of the recorder buttons (GitHub issue #2): stable
 * button cells, the arming delay for buttons that just appeared, and the
 * in-page confirmation for Discard and Delete.
 */
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
  answerConfirm,
  confirmDialog,
} = require("./support/recorder-fixture");

const DESTRUCTIVE = ["cancel", "discard", "delete"];
// Longer than in production, so the "too fast" taps of these tests stay
// inside the window even on a slow test machine.
const SLOW_TIMING = { armingDelayMs: 1500, confirmDelayMs: 500 };
const SAVED_REFERENCE = "rec_s1_touch_safety_signature";
const SAVED_BODY = { success: true, file_reference: SAVED_REFERENCE, file_name: "t.webm", mime_type: "audio/webm", file_size: 10 };

const button = (page, action) => page.locator(`[data-mrq-action="${action}"]`);
const root = (page) => page.locator("[data-mrq-root]");

/** Wait until a button that just appeared accepts pointer taps. */
async function waitUntilArmed(page, action) {
  await expect(button(page, action)).not.toHaveAttribute("data-mrq-arming", "1", { timeout: 5000 });
}

async function centerOf(page, action) {
  const box = await button(page, action).boundingBox();
  return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
}

/** The visible action button under a point, or "" when there is none. */
function actionAt(page, point) {
  return page.evaluate(({ x, y }) => {
    const element = document.elementFromPoint(x, y);
    const target = element && element.closest("[data-mrq-action]");
    return target && !target.hidden ? target.getAttribute("data-mrq-action") : "";
  }, point);
}

/**
 * Tap a button with the mouse, wait for the next state and report which
 * button now sits where the finger was: the hazard table of issue #2.
 */
async function tapAndLook(page, rows, action, expectedState) {
  const from = await root(page).getAttribute("data-mrq-state");
  const point = await centerOf(page, action);
  await page.mouse.click(point.x, point.y);
  await expect(root(page)).toHaveAttribute("data-mrq-state", expectedState, { timeout: 10000 });
  rows.push({ from, click: action, to: expectedState, samePosition: await actionAt(page, point) });
}

for (const viewport of [{ width: 1280, height: 900 }, { width: 375, height: 812 }]) {
  for (const variant of ["audiorecording", "videorecording"]) {
    test(`${variant} ${viewport.width}px: no tap lands on a destructive button that replaced the tapped one`, async ({ page }) => {
      await page.setViewportSize(viewport);
      // Upload answers in order: fail once, then succeed.
      const uploadResults = [{ status: 500, body: { success: false, error_code: "INTERNAL_ERROR" } }];
      await routeUpload(page, async () => uploadResults.shift() || { body: SAVED_BODY });
      await loadFixture(page, variant, { mediaMocks: { delayPermission: true } });
      const rows = [];

      await tapAndLook(page, rows, "start", "requesting_permission");
      await page.evaluate(() => window.__grantPermission());
      await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
      await tapAndLook(page, rows, "pause", "paused");
      await tapAndLook(page, rows, "resume", "recording");
      await tapAndLook(page, rows, "stop", "stopped");
      await tapAndLook(page, rows, "play-preview", "previewing");
      await tapAndLook(page, rows, "play-preview", "stopped");
      await tapAndLook(page, rows, "upload", "upload_error");
      await tapAndLook(page, rows, "upload", "upload_success");
      await tapAndLook(page, rows, "play-preview", "previewing");
      await tapAndLook(page, rows, "play-preview", "upload_success");
      await tapAndLook(page, rows, "rerecord", "ready");

      // Second take: Finish from Pause, Save from Preview.
      await page.evaluate(() => { window.__mediaRequests.length = 0; });
      await button(page, "start").click();
      await page.evaluate(() => window.__grantPermission());
      await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
      await tapAndLook(page, rows, "pause", "paused");
      await tapAndLook(page, rows, "stop", "stopped");
      await tapAndLook(page, rows, "play-preview", "previewing");
      await tapAndLook(page, rows, "upload", "upload_success");

      console.log(`Hazard table ${variant} ${viewport.width}px\n` + rows.map((row) =>
        `${row.from} | ${row.click} -> ${row.to} | same position: ${row.samePosition || "-"}`).join("\n"));
      expect(rows.filter((row) => DESTRUCTIVE.includes(row.samePosition))).toEqual([]);
    });
  }
}

test("a fast second tap after Finish neither discards nor saves", async ({ page }) => {
  let uploads = 0;
  await routeUpload(page, async () => { uploads += 1; return { body: SAVED_BODY }; });
  await loadFixture(page, "audiorecording", { timing: SLOW_TIMING });
  await button(page, "start").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  await waitUntilArmed(page, "stop");

  // A double tap on Finish: the second tap hits Save, which just appeared
  // in Finish's cell. Discard keeps its own cell in the danger row.
  const point = await centerOf(page, "stop");
  await page.mouse.click(point.x, point.y);
  await page.mouse.click(point.x, point.y);
  await expect(button(page, "upload")).toHaveAttribute("data-mrq-arming", "1");

  await expect(root(page)).toHaveAttribute("data-mrq-state", "stopped");
  await expect(confirmDialog(page)).toHaveCount(0);
  expect(uploads).toBe(0);
  expect(await page.evaluate(() => Boolean(Object.values(window.MediaRecordingQuestion.controllers)[0].recordingBlob))).toBe(true);

  // Once armed, the buttons work normally.
  await waitUntilArmed(page, "upload");
  await button(page, "upload").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "upload_success");
  expect(uploads).toBe(1);
});

test("a fast tap after Save does not delete the saved recording", async ({ page }) => {
  let deletes = 0;
  await routeUpload(page, async () => ({ body: SAVED_BODY }));
  await page.route("https://upload.test/api/v1/recordings/delete", async (route) => {
    deletes += 1;
    await route.fulfill({ status: 200, contentType: "application/json", body: JSON.stringify({ success: true, deleted: true }) });
  });
  await loadFixture(page, "audiorecording", { timing: SLOW_TIMING });
  await button(page, "start").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  await waitUntilArmed(page, "stop");
  await button(page, "stop").click();
  await waitUntilArmed(page, "upload");

  await button(page, "upload").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "upload_success");
  await button(page, "delete").click();

  await expect(confirmDialog(page)).toHaveCount(0);
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(SAVED_REFERENCE);
  expect(deletes).toBe(0);
});

test("a fast tap after Start does not cancel the device preparation", async ({ page }) => {
  await loadFixture(page, "videorecording", { timing: SLOW_TIMING, mediaMocks: { delayPermission: true } });
  await button(page, "start").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "requesting_permission");
  await button(page, "cancel").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "requesting_permission");

  await page.evaluate(() => window.__grantPermission());
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
});

test("the confirmation keeps Yes disabled briefly, focuses Keep and treats Escape as Keep", async ({ page }) => {
  await loadFixture(page, "audiorecording", { timing: SLOW_TIMING });
  await button(page, "start").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  await waitUntilArmed(page, "stop");
  await button(page, "stop").click();
  await waitUntilArmed(page, "discard");

  await button(page, "discard").click();
  const dialog = confirmDialog(page);
  await expect(dialog).toBeVisible();
  await expect(dialog).toHaveAttribute("role", "alertdialog");
  await expect(dialog).toContainText("Discard this recording?");
  await expect(dialog.locator("[data-mrq-confirm=keep]")).toBeFocused();
  await expect(dialog.locator("[data-mrq-confirm=keep]")).toHaveText("Keep recording");
  await expect(dialog.locator("[data-mrq-confirm=yes]")).toBeDisabled();
  await expect(dialog.locator("[data-mrq-confirm=yes]")).toBeEnabled({ timeout: 2000 });

  await page.keyboard.press("Escape");
  await expect(dialog).toHaveCount(0);
  await expect(root(page)).toHaveAttribute("data-mrq-state", "stopped");

  await button(page, "discard").click();
  await expect(confirmDialog(page).locator("[data-mrq-confirm=yes]")).toBeEnabled({ timeout: 2000 });
  await answerConfirm(page, "yes");
  await expect(root(page)).toHaveAttribute("data-mrq-state", "ready");
});

test("keyboard activation is never delayed", async ({ page }) => {
  // Arming outlasts the whole test: every pointer tap would be ignored.
  await loadFixture(page, "audiorecording", { timing: { armingDelayMs: 60000, confirmDelayMs: 500 } });
  await button(page, "start").focus();
  await page.keyboard.press("Enter");
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });

  // Finish has just appeared and still rejects pointer taps.
  await button(page, "stop").focus();
  await expect(button(page, "stop")).toHaveAttribute("data-mrq-arming", "1");
  await page.keyboard.press("Enter");
  await expect(root(page)).toHaveAttribute("data-mrq-state", "stopped");

  await button(page, "discard").focus();
  await expect(button(page, "discard")).toHaveAttribute("data-mrq-arming", "1");
  await page.keyboard.press("Space");
  await expect(confirmDialog(page)).toBeVisible();
});

test("German confirmation texts are translated", async ({ page }) => {
  await loadFixture(page, "audiorecording", { answerValue: SAVED_REFERENCE, language: "de" });
  await expect(button(page, "delete")).toHaveText("Löschen");
  await button(page, "delete").click();
  await expect(confirmDialog(page).locator("[data-mrq-confirm=keep]")).toHaveText("Aufnahme behalten");
  await expect(confirmDialog(page).locator("[data-mrq-confirm=yes]")).toHaveText("Löschen");
  await answerConfirm(page, "keep");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(SAVED_REFERENCE);
});

/** Top edges of the parts that must stay put, plus the page scroll position. */
function recorderLayout(page) {
  return page.evaluate(() => {
    const root = document.querySelector("[data-mrq-root]");
    const top = (selector) => Math.round(root.querySelector(selector).getBoundingClientRect().top);
    return {
      scrollY: Math.round(window.scrollY),
      preview: top(".mrq__preview"),
      status: top(".mrq__status-row"),
      primaryRow: top(".mrq__action-row--primary"),
      dangerRow: top(".mrq__action-row--danger"),
    };
  });
}

function expectSameLayout(before, after) {
  for (const key of Object.keys(before)) {
    expect(Math.abs(after[key] - before[key]), `${key} moved from ${before[key]} to ${after[key]}`).toBeLessThanOrEqual(2);
  }
}

for (const variant of ["audiorecording", "videorecording"]) {
  test(`${variant}: Finish and Save neither move the recorder nor scroll the page on a phone`, async ({ page }) => {
    await page.setViewportSize({ width: 393, height: 852 });
    await routeUpload(page, async () => ({ body: SAVED_BODY }));
    await loadFixture(page, variant, { mediaMocks: { audioLevel: 0.3, cameraSize: { width: 720, height: 1280 } } });
    // A long page scrolled so the recorder sits low on the screen, as in a survey.
    await page.evaluate(() => {
      document.body.insertAdjacentHTML("beforeend", '<div style="height: 2000px"></div>');
      document.querySelector("[data-mrq-root]").scrollIntoView({ block: "end" });
    });
    await button(page, "start").click();
    await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
    await expect(page.locator(".mrq__level")).toBeVisible();
    // Bring the buttons into view first: Playwright scrolls a button it clicks
    // into view, which would show up as a page scroll.
    await page.locator(".mrq__action-row--danger").evaluate((row) => row.scrollIntoView({ block: "end" }));
    const recording = await recorderLayout(page);

    await button(page, "stop").click();
    await expect(root(page)).toHaveAttribute("data-mrq-state", "stopped");
    expectSameLayout(recording, await recorderLayout(page));

    await button(page, "upload").click();
    await expect(root(page)).toHaveAttribute("data-mrq-state", "upload_success");
    expectSameLayout(recording, await recorderLayout(page));
  });
}

test("video box takes the portrait camera's shape and keeps it after Finish and Save", async ({ page }) => {
  await page.setViewportSize({ width: 393, height: 852 });
  await routeUpload(page, async () => ({ body: SAVED_BODY }));
  await loadFixture(page, "videorecording", { mediaMocks: { cameraSize: { width: 720, height: 1280 } } });
  const rect = (selector) => page.locator(selector).evaluate((element) => {
    const box = element.getBoundingClientRect();
    return { top: Math.round(box.top), width: Math.round(box.width), height: Math.round(box.height) };
  });

  await button(page, "start").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  const live = await rect("[data-mrq-video-live]");
  // Portrait 9:16, so the camera image fills the box instead of a small picture in a black landscape box.
  expect(Math.abs(live.width / live.height - 720 / 1280)).toBeLessThan(0.01);
  // At most half the screen height, so the buttons stay in view.
  expect(live.height).toBeLessThanOrEqual(Math.ceil(852 * 0.5));
  // iOS Safari drew the camera small inside the box during recording when the
  // live element had a forced ratio: it keeps the stream's own ("auto").
  const liveRatio = await page.locator("[data-mrq-video-live]").evaluate((element) => getComputedStyle(element).aspectRatio);
  expect(liveRatio).toMatch(/^auto /);

  await button(page, "stop").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "stopped");
  const recorded = await rect("[data-mrq-video-recorded]");
  for (const key of ["top", "width", "height"]) {
    expect(Math.abs(recorded[key] - live[key]), `recorded ${key}`).toBeLessThanOrEqual(2);
  }

  await button(page, "upload").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "upload_success");
  const saved = await rect("[data-mrq-video-recorded]");
  for (const key of ["top", "width", "height"]) {
    expect(Math.abs(saved[key] - live[key]), `saved ${key}`).toBeLessThanOrEqual(2);
  }
});

test("a landscape camera keeps a landscape box on a wide screen", async ({ page }) => {
  await loadFixture(page, "videorecording", { mediaMocks: { cameraSize: { width: 1280, height: 720 } } });
  await button(page, "start").click();
  await expect(root(page)).toHaveAttribute("data-mrq-state", "recording", { timeout: 10000 });
  const box = await page.locator("[data-mrq-video-live]").boundingBox();
  expect(Math.abs(box.width / box.height - 16 / 9)).toBeLessThan(0.02);
});

test("the layout debug panel appears only with mrqdebug=1", async ({ page }) => {
  await loadFixture(page, "videorecording");
  await expect(page.locator("[data-mrq-debug]")).toHaveCount(0);
});
