// SPDX-License-Identifier: GPL-3.0-only

// Recording questions in LimeSurvey 7's CLASSIC question editor (run by
// scripts/test-integration.ps1): open a plain Short text question, check that
// only "Record the answer" is shown until it records, set it to audio with
// quality High, save, and take the activated survey to see the recorder.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const { base, fixture, login } = require('./support.cjs');

(async () => {
  const browser = await chromium.launch({args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream']});
  try {
    const {sid} = fixture('attributeSurvey');
    const {qid, code} = fixture('shortTextQuestion', `--sid=${sid}`);
    const {page} = await login(browser, undefined, undefined, {viewport: {width: 1500, height: 1100}});
    await page.goto(`${base}/index.php/questionAdministration/edit?questionId=${qid}&tabOverviewEditor=editor`);
    await page.waitForLoadState('networkidle');

    // The plugin's settings live in their own "Recording" section.
    await page.locator('#button-collapse-Recording').click();
    const setting = name => page.locator(`[name="advancedSettings[recording][${name}]"]`);
    await expect(setting('mrq_recording')).toBeVisible();
    // An ordinary text question shows only the switch, not the other recording settings.
    await expect(setting('mrq_quality')).toBeHidden();

    await setting('mrq_recording').selectOption('audio');
    await expect(setting('mrq_quality')).toBeVisible();
    await setting('mrq_quality').selectOption('high');
    await Promise.all([
      page.waitForLoadState('networkidle'),
      page.locator('#save-button-create-question').click(),
    ]);
    // The classic editor saves with a form post; wait until it is stored.
    await expect.poll(() => fixture('attributes', `--sid=${sid}`)[code].attributes, {timeout: 15000})
      .toMatchObject({mrq_recording: 'audio', mrq_quality: 'high'});
    assert.equal(fixture('attributes', `--sid=${sid}`)[code].theme, 'shortfreetext', 'the question keeps LimeSurvey\'s own theme');

    // The saved question records in the running survey.
    fixture('activate', `--sid=${sid}`);
    const respondent = await (await browser.newContext({permissions: ['microphone']})).newPage();
    await respondent.goto(`${base}/index.php/${sid}?newtest=Y&lang=en`);
    await expect(respondent.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-variant', 'audiorecording');
    assert.equal(await respondent.locator('input[type=text][name^=Q]').count(), 0, 'no text field');
    console.log('Classic editor: Short text + Record the answer saved and recording');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
