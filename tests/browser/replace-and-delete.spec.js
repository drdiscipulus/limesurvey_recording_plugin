// SPDX-License-Identifier: GPL-3.0-only

// Replacing a saved recording, discarding a take and deleting from the server.
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
  useSurveyOrigin,
  uploadBodyText,
  answerConfirm,
  confirmDialog,
} = require("./support/recorder-fixture");

test("same-page re-record chains the newly returned signed reference", async ({ page }) => {
  let requestCount = 0;

  await routeUpload(page, async (request) => {
    requestCount += 1;
    const requestBody = uploadBodyText(request);

    if (requestCount === 1) {
      expect(requestBody).not.toContain('name="previous_file_reference"');
    } else {
      expect(requestBody).toContain('name="previous_file_reference"');
      expect(requestBody).toContain("rec_s1_first_upload_signature");
    }

    return {
      body: {
        success: true,
        file_reference:
          requestCount === 1
            ? "rec_s1_first_upload_signature"
            : "rec_s1_replacement_upload_signature",
        file_name: "audio.webm",
        mime_type: "audio/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page);
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(
    "rec_s1_first_upload_signature"
  );

  await page.getByRole("button", { name: "Replace" }).click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(
    "rec_s1_first_upload_signature"
  );
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(
    "rec_s1_replacement_upload_signature"
  );
  expect(requestCount).toBe(2);
});

test("failed or abandoned re-record preserves the previous valid answer", async ({ page }) => {
  let uploadRequests = 0;

  await routeUpload(page, async (request) => {
    uploadRequests += 1;
    const requestBody = uploadBodyText(request);
    expect(requestBody).toContain('name="previous_file_reference"');
    expect(requestBody).toContain("rec_s1_previous_valid_signature");
    return {
      status: 500,
      body: { success: false, message: "Upload failed. The server reported an error." },
    };
  });

  const previousReference = "rec_s1_previous_valid_signature";
  await loadFixture(page, "audiorecording", { answerValue: previousReference });

  await page.getByRole("button", { name: "Replace" }).click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(previousReference);

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(true);

  await page.evaluate(() => {
    window.__submitted = false;
  });
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "upload_error");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(previousReference);
  expect(uploadRequests).toBe(1);

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(true);
});

for (const variant of ['audiorecording', 'videorecording']) {
  test(`${variant}: discard can be cancelled, resets an attempt and preserves a saved replacement`, async ({ page }) => {
    let uploads = 0;
    await routeUpload(page, async () => {
      uploads += 1;
      return { status: 500, body: { success: false } };
    });
    await loadFixture(page, variant);
    await page.getByRole('button', { name: 'Start', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Finish' })).toBeVisible();
    await page.getByRole('button', { name: 'Discard', exact: true }).click();
    await answerConfirm(page, 'keep');
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'recording');
    await page.getByRole('button', { name: 'Discard', exact: true }).click();
    await answerConfirm(page, 'yes');
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'ready');
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('');
    await expect(page.locator('[data-mrq-timer]')).toBeHidden();
    await page.getByRole('button', { name: 'Start', exact: true }).click();
    await page.getByRole('button', { name: 'Pause', exact: true }).click();
    await page.getByRole('button', { name: 'Discard', exact: true }).click();
    await answerConfirm(page, 'yes');
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'ready');
    expect(uploads).toBe(0);

    const previousReference = 'rec_s1_previous_valid_signature';
    await loadFixture(page, variant, { answerValue: previousReference });
    await page.getByRole('button', { name: 'Replace', exact: true }).click();
    await page.getByRole('button', { name: 'Start', exact: true }).click();
    await page.getByRole('button', { name: 'Discard', exact: true }).click();
    await answerConfirm(page, 'yes');
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'ready');
    await expect(page.getByRole('button', { name: 'Start', exact: true })).toBeVisible();
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue(previousReference);
    expect(uploads).toBe(0);
    // Starting again must still preserve the saved answer if this attempt fails.
    await page.getByRole('button', { name: 'Start', exact: true }).click();
    await page.getByRole('button', { name: 'Finish', exact: true }).click();
    await page.locator('[data-mrq-action="upload"]').click();
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'upload_error');
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue(previousReference);
    expect(uploads).toBe(1);
  });
}

for (const variant of ['audiorecording', 'videorecording']) {
  test(`${variant}: saved Delete preserves the answer on failure and clears it only on confirmed deletion`, async ({page}) => {
    const reference = 'rec_s1_saved_delete_signature';
    await useSurveyOrigin(page);
    await routeUpload(page, async () => ({body:{success:true,file_reference:reference,file_name:'saved.webm',mime_type:'audio/webm',file_size:10}}));
    let deletes=0;
    await page.route('https://upload.test/api/v1/recordings/delete', async route => {
      deletes++;
      expect(route.request().headers().authorization).toBe('Bearer signed-token');
      expect(route.request().postData()).toContain(reference);
      await route.fulfill({status:deletes===1?500:200, contentType:'application/json', body:JSON.stringify(deletes===1?{success:false}:{success:true,deleted:true,file_reference:reference})});
    });
    await loadFixture(page,variant);
    await page.getByRole('button',{name:'Start',exact:true}).click();
    await page.getByRole('button',{name:'Finish',exact:true}).click();
    await page.getByRole('button',{name:'Save',exact:true}).click();
    await expect(page.locator('[data-mrq-status]')).toHaveText('Recording saved.');
    await expect(page.getByRole('button', {name:'Next',exact:true})).toBeEnabled();
    await expect(page.getByRole('button',{name:'Replace',exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Preview',exact:true}).click();
    await expect(page.getByRole('button',{name:'Delete',exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Delete',exact:true}).click();
    await answerConfirm(page, 'keep');
    expect(deletes).toBe(0);
    await page.getByRole('button',{name:'Delete',exact:true}).click();
    await answerConfirm(page, 'yes');
    await expect(page.locator('[data-mrq-status]')).toHaveText('Deletion could not be confirmed. Please retry Delete.');
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue(reference);
    await page.getByRole('button',{name:'Delete',exact:true}).click();
    await answerConfirm(page, 'yes');
    await expect(page.getByRole('button',{name:'Start',exact:true})).toBeVisible();
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('');
    expect(deletes).toBe(2);
    await expect(page.getByRole('button', {name:'Next',exact:true})).toBeEnabled();
    // Stale native answer markup must not restore a deleted recording on reload.
    await loadFixture(page,variant,{answerValue:reference});
    await expect(page.getByRole('button',{name:'Start',exact:true})).toBeVisible();
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('');
  });
}

test('German deletion labels are intact', async ({page}) => {
  await loadFixture(page, 'audiorecording', {answerValue:'rec_s1_previous_valid_signature'});
  await page.evaluate(() => Object.values(window.MediaRecordingQuestion.controllers)[0].applyLanguage('de'));
  await expect(page.getByRole('button', {name:'Löschen', exact:true})).toBeVisible();
  await page.getByRole('button', {name:'Löschen', exact:true}).click();
  await expect(confirmDialog(page)).toContainText('löschen?');
  await expect(confirmDialog(page)).toContainText('rückgängig');
  await expect(confirmDialog(page).locator('[data-mrq-confirm=yes]')).toHaveText('Löschen');
  await answerConfirm(page, 'keep');
  await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('rec_s1_previous_valid_signature');
});
