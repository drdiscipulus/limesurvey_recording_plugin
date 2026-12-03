// SPDX-License-Identifier: GPL-3.0-only

// Interplay with LimeSurvey navigation and mandatory validation.
const { expect, test } = require("@playwright/test");
const {
  recordingShellMarkup,
  loadFixture,
  routeUpload,
  useSurveyOrigin,
} = require("./support/recorder-fixture");

test("a saved recording hides LimeSurvey's stale mandatory error and restores it after deletion", async ({ page }) => {
  const reference = "rec_mandatory_notice_01";
  await useSurveyOrigin(page);
  await routeUpload(page, async () => ({ body: { success: true, file_reference: reference, file_name: "s.webm", mime_type: "audio/webm", file_size: 10 } }));
  await page.route("https://upload.test/api/v1/recordings/delete", (route) => route.fulfill({ status: 200, contentType: "application/json",
    body: JSON.stringify({ success: true, deleted: true, file_reference: reference }) }));
  await loadFixture(page, "audiorecording", { bodyMarkup: `
    <form id="survey-form">
      <div id="question101" class="question-container mandatory input-error">
        <div class="question-valid-container"><div class="ls-question-mandatory ls-question-mandatory-initial text-danger" role="alert">This question is mandatory</div></div>
        ${recordingShellMarkup("audiorecording", { questionId: "101", questionCode: "audio_q" })}
      </div>
      <button type="submit">Next</button>
    </form>` });
  const question = page.locator("#question101");
  const notice = page.getByRole("alert").filter({ hasText: "This question is mandatory" });
  await expect(notice).toBeVisible();
  await page.getByRole("button", { name: "Start", exact: true }).click();
  await page.getByRole("button", { name: "Finish", exact: true }).click();
  await expect(notice).toBeVisible();
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
  await expect(notice).toBeHidden();
  await expect(question).not.toHaveClass(/input-error/);
  page.once("dialog", (dialog) => dialog.accept());
  await page.getByRole("button", { name: "Delete", exact: true }).click();
  await expect(page.getByRole("button", { name: "Start", exact: true })).toBeVisible();
  await expect(notice).toBeVisible();
  await expect(question).toHaveClass(/input-error/);
});

test("an empty required recorder delegates Previous and Next to native LimeSurvey", async ({ page }) => {
  await loadFixture(page, "audiorecording");
  const submitted = await page.evaluate(() => {
    const form = document.querySelector("[data-mrq-root]").closest("form");
    return ["moveprev", "movenext"].map(value => {
      const button = document.createElement("button");
      button.name = "move";
      button.value = value;
      form.appendChild(button);
      const event = new SubmitEvent("submit", {cancelable: true, submitter: button});
      window.__submitted = false;
      form.dispatchEvent(event);
      return window.__submitted;
    });
  });
  expect(submitted).toEqual([true, true]);
});

test('navigation is never disabled by the plugin, but active optional recordings are protected', async ({page}) => {
  await loadFixture(page,'audiorecording',{required:false});
  const next=page.getByRole('button',{name:'Next',exact:true});
  await expect(next).toBeEnabled();
  await page.getByRole('button',{name:'Start',exact:true}).click();
  await expect(next).toBeEnabled();
  await next.click();
  expect(await page.evaluate(()=>window.__submitted)).toBe(false);
  page.once('dialog',d=>d.accept());
  await page.getByRole('button',{name:'Discard',exact:true}).click();
  await next.click();
  expect(await page.evaluate(()=>window.__submitted)).toBe(true);
  await loadFixture(page,'audiorecording');
  await expect(next).toBeEnabled();
  await next.evaluate(e=>e.disabled=true);
  await page.getByRole('button',{name:'Start',exact:true}).click();
  await expect(next).toBeDisabled();
});
