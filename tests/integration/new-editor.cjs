// SPDX-License-Identifier: GPL-3.0-only

// Recording questions in LimeSurvey 7's NEW editor (run by scripts/test-integration.ps1):
// add a Short text question in the editor, set "Record the answer" to audio,
// quality High and mandatory, save, activate, take the survey (record, save,
// mandatory, submit), and check the stored answer, the media and the
// Recordings page overview.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { base, fixture, recordingMetadata, login, clickAction } = require('./support.cjs');

// The new editor needs room for its settings panel.
async function adminPage(browser) {
  return (await login(browser, undefined, undefined, {viewport: {width: 1500, height: 1100}})).page;
}

// The editor's onboarding tour can lay an overlay over the page; dispatched
// clicks reach React's handlers regardless.
const press = locator => locator.dispatchEvent('click');

async function waitForSave(page, action, timeout = 30000) {
  const saved = page.waitForResponse(response => response.url().includes('/rest/v1/survey-detail/') && response.request().method() === 'PATCH' && response.ok(), {timeout});
  await action();
  await saved;
  await page.waitForTimeout(500);
}

// Choose an option of a react-select setting and wait until LimeSurvey has
// saved it. The editor saves asynchronously and, while it is still saving or
// reloading the question, sometimes drops a choice; its save response can
// also come before the test listens. So the test waits for the saved state
// in the database (isSaved), not for a response, and chooses again if the
// value does not arrive. While it re-renders the settings panel, a click
// can also miss the menu; the keyboard (focus, ArrowDown) opens it then.
async function chooseOption(page, settingLabel, optionText, isSaved) {
  const attempts = 5;
  for (let attempt = 1; ; attempt++) {
    await page.waitForLoadState('networkidle');
    await settingLabel.scrollIntoViewIfNeeded();
    const select = settingLabel.locator('xpath=..');
    const option = page.locator('.select__option').filter({hasText: new RegExp(`^${optionText}$`)}).first();
    try {
      await select.locator('.select__control').click({force: true});
      if (!(await option.isVisible())) {
        await option.waitFor({timeout: 2000}).catch(async () => {
          await select.locator('input').first().focus();
          await page.keyboard.press('ArrowDown');
        });
      }
      await option.waitFor({timeout: 5000});
      await option.click({force: true});
    } catch (error) {
      if (attempt === attempts) throw error;
      await page.keyboard.press('Escape');
      await page.waitForTimeout(1000);
      continue;
    }
    for (let check = 0; check < 20; check++) {
      if (isSaved()) {
        await page.waitForLoadState('networkidle');
        return;
      }
      await page.waitForTimeout(500);
    }
    if (attempt === attempts) throw new Error(`"${optionText}" was not saved after ${attempt} attempts`);
    await page.keyboard.press('Escape');
  }
}

async function recordAndSave(page) {
  await clickAction(page, 'start');
  await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'recording', {timeout: 15000});
  await page.waitForTimeout(1300);
  await clickAction(page, 'stop');
  await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'stopped');
  const uploaded = page.waitForResponse(r => r.url().includes('/api/v1/recordings') && r.request().method() === 'POST');
  await clickAction(page, 'upload');
  assert.equal((await uploaded).status(), 201);
  await page.waitForFunction(() => document.querySelector('[data-mrq-answer-field]')?.value.startsWith('rec_s1_'));
  return page.locator('[data-mrq-answer-field]').inputValue();
}

(async () => {
  const browser = await chromium.launch({args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream']});
  const evidence = {};
  try {
    const {sid} = fixture('attributeSurvey');
    evidence.sid = sid;

    // 1. New editor: add Short text, switch on recording and mandatory, save.
    const editor = await adminPage(browser);
    await editor.goto(`${base}/index.php/editorLink/index?route=survey%2F${sid}`);
    await editor.waitForURL(/\/editor\//);
    await editor.locator('[data-testid="add-question-button"]').last().waitFor();
    await editor.waitForLoadState('networkidle');
    await press(editor.locator('[data-testid="add-question-button"]').last());
    const shortText = editor.getByText('Short text', {exact: true}).first();
    await shortText.waitFor();
    await waitForSave(editor, () => press(shortText));
    let questions = fixture('attributes', `--sid=${sid}`);
    const code = Object.keys(questions)[0];
    assert.equal(questions[code].type, 'S');
    assert.equal(questions[code].theme, 'shortfreetext');

    await expect(editor.getByText('Question settings')).toBeVisible();
    assert.ok(!(await editor.locator('body').innerText()).includes("isn't supported in the new editor"), 'the question is supported');
    await press(editor.getByText('Advanced', {exact: true}).first());
    const expandAll = editor.getByText('Expand all', {exact: true});
    await expandAll.first().waitFor();
    await press(expandAll.first());
    // The new editor shows captions but no help texts: the retention period (7 days here) is in the caption.
    const recordSetting = editor.getByText('Record the answer (deleted after 7 days)', {exact: true}).first();
    await recordSetting.waitFor();
    await recordSetting.scrollIntoViewIfNeeded();
    const savedAttribute = (name, value) => () => fixture('attributes', `--sid=${sid}`)[code].attributes[name] === value;
    await chooseOption(editor, recordSetting, 'Audio recording', savedAttribute('mrq_recording', 'audio'));
    // Picture for the survey authors' guide (docs/images/create-new-editor.png).
    await editor.mouse.move(0, 0);
    await recordSetting.scrollIntoViewIfNeeded();
    await editor.screenshot({path: 'test-results/create-new-editor.png'});
    // Quality High: unprocessed audio for acoustic analysis.
    const qualitySetting = editor.getByText('Quality', {exact: true}).first();
    await qualitySetting.scrollIntoViewIfNeeded();
    await chooseOption(editor, qualitySetting, 'High', savedAttribute('mrq_quality', 'high'));
    // The switches declare Yes/No options, so the editor shows their default
    // (re-recording allowed) as selected instead of neither value.
    const rerecord = editor.locator('input[name="attributes.mrq_allow_rerecord"]');
    await rerecord.first().scrollIntoViewIfNeeded();
    await expect(rerecord.and(editor.locator('[value="1"]'))).toBeChecked();
    await expect(rerecord.and(editor.locator('[value="0"]'))).not.toBeChecked();
    await expect(editor.locator('input[name="attributes.mrq_technical_check"][value="0"]')).toBeChecked();
    // Mandatory: the "On" option next to the Mandatory label of the General section.
    const mandatory = editor.getByText('Mandatory', {exact: true}).first().locator('xpath=ancestor::*[.//label or .//button][1]');
    await waitForSave(editor, async () => {
      await press(mandatory.getByText('On', {exact: true}).first());
    });
    await editor.screenshot({path: 'test-results/new-editor-settings.png'});
    questions = fixture('attributes', `--sid=${sid}`);
    assert.equal(questions[code].attributes.mrq_recording, 'audio', 'Record the answer is saved');
    assert.equal(questions[code].mandatory, 'Y', 'Mandatory is saved');
    assert.equal(questions[code].attributes.mrq_quality, 'high', 'Quality High is saved');
    evidence.question = {code, qid: questions[code].qid, field: questions[code].field};

    // 2. Activate and take the survey.
    fixture('activate', `--sid=${sid}`);
    const respondent = await (await browser.newContext({permissions: ['microphone', 'camera']})).newPage();
    const errors = [];
    respondent.on('pageerror', error => errors.push(error.message));
    await respondent.goto(`${base}/index.php/${sid}?newtest=Y&lang=en`);
    await expect(respondent.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-variant', 'audiorecording');
    assert.equal(await respondent.locator('input[type=text][name^=Q]').count(), 0, 'no text field');
    await respondent.locator('#ls-button-submit').click();
    await respondent.waitForLoadState('networkidle');
    assert.equal(await respondent.locator('[data-mrq-root]').count(), 1, 'mandatory recording blocks Next');
    const notice = respondent.locator('#bootstrap-alert-box-modal.show [data-bs-dismiss="modal"]').last();
    if (await notice.isVisible()) { await notice.click(); }
    const reference = await recordAndSave(respondent);
    await respondent.locator('#ls-button-submit').click();
    await respondent.waitForLoadState('networkidle');
    assert.match(await respondent.locator('body').innerText(), /saved|completed|Thank you/i);
    assert.deepEqual(errors, []);
    const response = fixture('responses', `--sid=${sid}`).reverse().find(row => row.submitdate);
    assert.equal(response[questions[code].field], reference, 'the reference is the saved answer');
    const metadata = recordingMetadata(reference);
    assert.deepEqual([metadata.survey_id, metadata.question_code, metadata.media_type, metadata.status], [String(sid), code, 'audio', 'active']);
    // What the (fake) microphone delivered for Audio High: no browser processing.
    assert.equal(metadata.capture.preset, 'high');
    assert.deepEqual([metadata.capture.echoCancellation, metadata.capture.noiseSuppression, metadata.capture.autoGainControl], [false, false, false]);
    evidence.capture = metadata.capture;
    evidence.reference = reference;

    // 3. The Recordings page names the question with medium and quality and lists the recording.
    const page = await adminPage(browser);
    await page.goto(`${base}/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=${sid}`);
    await expect(page.locator(`[data-mrq-recording-question="${code}"]`)).toHaveText(`${code} (Audio recording, High)`);
    await expect(page.locator(`[data-mrq-recording="${reference}"]`)).toBeVisible();

    fs.mkdirSync('test-results/evidence', {recursive: true});
    fs.writeFileSync('test-results/evidence/new-editor.json', JSON.stringify(evidence, null, 2));
    console.log('New editor: Short text + Record the answer saved, recorded, submitted and listed');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
