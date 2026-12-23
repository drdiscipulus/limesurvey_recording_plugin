// SPDX-License-Identifier: GPL-3.0-only

// What happens to a take when the phone, the network or the respondent
// interrupts: a stalled upload, a locked phone, a device that disappears,
// Back or reload with an unsaved take. The take must never be lost silently.
const { expect, test } = require("@playwright/test");
const { loadFixture, recordTake, routeUpload, uploadBodyText, useSurveyOrigin } = require("./support/recorder-fixture");

const ROOT = "[data-mrq-root]";
const SAVED = { body: { success: true, file_reference: "rec_interrupted_01", file_name: "a.webm", mime_type: "audio/webm", file_size: 10 } };
const button = (page, name) => page.getByRole("button", { name, exact: true });
const expectState = (page, state) => expect(page.locator(ROOT)).toHaveAttribute("data-mrq-state", state);
/** Run fn(recorder) on the page's MediaRecorder. */
const withRecorder = (page, fn) => page.evaluate(`(${fn})(Object.values(window.MediaRecordingQuestion.controllers)[0].mediaRecorder)`);

/** The first upload never gets an answer, the next one succeeds. */
async function stallFirstUpload(page) {
  const attempts = [];
  await page.route("https://upload.test/api/v1/recordings", async (route) => {
    attempts.push(route.request().headers()["idempotency-key"]);
    if (attempts.length === 1) { return; }
    await route.fulfill({ status: 201, headers: { "access-control-allow-origin": "*" }, contentType: "application/json", body: JSON.stringify(SAVED.body) });
  });
  return attempts;
}

test("an upload without an answer ends in Save again and is then stored once", async ({ page }) => {
  const attempts = await stallFirstUpload(page);
  await page.clock.install();
  await loadFixture(page);
  await button(page, "Start").click();
  await page.clock.runFor(4000); // countdown
  await expectState(page, "recording");
  await button(page, "Finish").click();
  await button(page, "Save").click();
  await expectState(page, "uploading");
  await page.clock.runFor(50000);
  await expectState(page, "uploading");
  await page.clock.runFor(15000);
  await expectState(page, "upload_error");
  await expect(page.locator("[data-mrq-status]")).toContainText("The connection to the server was interrupted.");
  await button(page, "Save").click();
  await expectState(page, "upload_success");
  expect(attempts).toHaveLength(2);
  expect(attempts[1], "the service recognises the retry").toBe(attempts[0]);
});

test("going offline during an upload offers Save again at once", async ({ page }) => {
  await stallFirstUpload(page);
  await loadFixture(page);
  await recordTake(page);
  await button(page, "Save").click();
  await expectState(page, "uploading");
  await page.evaluate(() => window.dispatchEvent(new Event("offline")));
  await expectState(page, "upload_error");
  await button(page, "Save").click();
  await expectState(page, "upload_success");
});

test("large takes get more time than the basic limit", async ({ page }) => {
  await stallFirstUpload(page);
  await page.clock.install();
  // 6 MB at 30 KB/s need 200 seconds on top of the basic minute.
  await loadFixture(page, "audiorecording", { mediaMocks: { mediaPayload: "x".repeat(6000000) } });
  await button(page, "Start").click();
  await page.clock.runFor(4000);
  await button(page, "Finish").click();
  await button(page, "Save").click();
  await page.clock.runFor(250000);
  await expectState(page, "uploading");
  await page.clock.runFor(15000);
  await expectState(page, "upload_error");
});

test("errors that a retry cannot solve do not offer one", async ({ page }) => {
  for (const [status, code, text] of [
    [429, "GRANT_UPLOAD_LIMIT", "Too many recordings were saved on this page. Please reload the page"],
    [401, "UNAUTHORIZED", "Your session has expired. Please reload the page"],
    [409, "REPLACEMENT_CONFLICT", "This page is no longer up to date. Please reload the page"],
  ]) {
    await page.unrouteAll();
    await routeUpload(page, async () => ({ status, body: { success: false, error_code: code } }));
    await loadFixture(page);
    await recordTake(page);
    await button(page, "Save").click();
    await expectState(page, "upload_error");
    await expect(page.locator("[data-mrq-status]")).toContainText(text);
    await expect(button(page, "Save")).toBeHidden();
    await expect(button(page, "Discard")).toBeVisible();
  }
});

test("a phone locked beyond the maximum duration keeps the take, with a duration the service accepts", async ({ page }) => {
  let duration = 0;
  await routeUpload(page, async (request) => {
    duration = Number(uploadBodyText(request).match(/name="duration_ms"\r\n\r\n(\d+)/)[1]);
    return SAVED;
  });
  await page.clock.install();
  await loadFixture(page, "audiorecording", { maxDurationSeconds: 120 });
  await button(page, "Start").click();
  await page.clock.runFor(4000);
  await expectState(page, "recording");
  // Timers sleep while the clock runs on: five minutes pass in one step.
  await page.clock.fastForward(300000);
  await expectState(page, "stopped");
  await button(page, "Save").click();
  await expectState(page, "upload_success");
  expect(duration).toBe(120000);
});

test("a device that disappears ends the recording and keeps the take", async ({ page }) => {
  await page.clock.install();
  await loadFixture(page);
  await button(page, "Start").click();
  await page.clock.runFor(4000);
  await page.clock.runFor(5000);
  await withRecorder(page, (recorder) => recorder.stop());
  await expectState(page, "stopped");
  const timer = await page.locator("[data-mrq-timer]").textContent();
  await page.clock.runFor(10000);
  await expect(page.locator("[data-mrq-timer]")).toHaveText(timer);
  await expect(button(page, "Save")).toBeVisible();
});

test("a recorder error keeps what was recorded, and never hangs without data", async ({ page }) => {
  await page.clock.install();
  await loadFixture(page);
  await button(page, "Start").click();
  await page.clock.runFor(4000);
  // The order the MediaRecorder standard sets: error, data, stop.
  await withRecorder(page, (recorder) => { recorder.dispatchEvent(new Event("error")); recorder.stop(); });
  await expectState(page, "stopped");
  await page.clock.runFor(5000);
  await expectState(page, "stopped");

  await loadFixture(page);
  await button(page, "Start").click();
  await page.clock.runFor(4000);
  await withRecorder(page, (recorder) => { recorder.dispatchEvent(new Event("error")); });
  await page.clock.runFor(2500);
  await expectState(page, "ready");
  await expect(button(page, "Start")).toBeVisible();
});

test("leaving the page asks first while a take is unsaved, and only then", async ({ page }) => {
  await useSurveyOrigin(page);
  await routeUpload(page, async () => SAVED);
  await loadFixture(page);
  const dialogs = [];
  page.on("dialog", async (dialog) => {
    dialogs.push(dialog.type());
    await dialog.dismiss(); // stay
  });
  const tryToLeave = () => page.evaluate(() => {
    const event = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
  });

  expect(await tryToLeave(), "before a recording").toBe(false);
  await button(page, "Start").click();
  await expectState(page, "recording");
  expect(await tryToLeave(), "while recording").toBe(true);
  await button(page, "Finish").click();
  await expectState(page, "stopped");
  expect(await tryToLeave(), "with an unsaved take").toBe(true);

  // The real thing once: the browser asks, and staying keeps the take.
  await page.evaluate(() => { window.location.href = "http://survey.test/other"; });
  await expect.poll(() => dialogs).toEqual(["beforeunload"]);
  await expectState(page, "stopped");

  await button(page, "Save").click();
  await expectState(page, "upload_success");
  expect(await tryToLeave(), "after saving").toBe(false);
});
