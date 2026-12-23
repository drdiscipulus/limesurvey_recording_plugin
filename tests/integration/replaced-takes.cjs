// SPDX-License-Identifier: GPL-3.0-only

// Replaced takes on a real LimeSurvey 7 stack (run by scripts/test-integration.ps1):
// a respondent records an answer, records it again, and submits the survey.
// Before the submit both takes exist (the first only as "superseded" and not
// listed); after the submit only the take in the saved answer is left.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const { base, recordingMetadata, login, RECORDING_SURVEY } = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

(async () => {
  const respondent = await new Respondent(RECORDING_SURVEY).open();
  await respondent.send(respondent.words());
  const [audio] = respondent.recorders();
  const first = await respondent.record(audio);
  const final = await respondent.record(audio, {previous: first});
  assert.equal(recordingMetadata(first).status, 'superseded', 'before the submit the replaced take still exists');
  await respondent.send({[audio.field]: final});
  assert.equal(recordingMetadata(first).status, 'superseded', 'saving a page alone deletes nothing');
  await respondent.finish();

  const replaced = recordingMetadata(first);
  assert.equal(replaced.status, 'deleted', 'the replaced take is deleted when the response is submitted');
  assert.equal(replaced.deleted_because_replaced_by, final);
  assert.equal(recordingMetadata(final).status, 'active', 'the take in the answer stays');
  console.log('Replaced takes: deleted on submit, final take kept');

  // Authors see the real retention period (7 days in this stack) in the classic editor.
  const browser = await chromium.launch();
  try {
    const {page} = await login(browser);
    await page.goto(`${base}/index.php/questionAdministration/edit?questionId=${audio.questionId}`);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('Recordings are deleted automatically 7 days after upload.');
    console.log('Retention notice in the classic question editor');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
