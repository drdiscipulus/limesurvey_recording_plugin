// SPDX-License-Identifier: GPL-3.0-only

// Question types "Audio recording" / "Video recording" in LimeSurvey 7's
// CLASSIC editor (run by scripts/test-integration.ps1): the plugin installs
// them itself, the type selector lists them in the group "Recordings", a
// Short free text question becomes a Video recording question with all
// recording settings but no "Record the answer" switch, it records, its
// recording is listed on the Recordings page, and the new editor still loads
// its settings (a theme without attributes broke them on LimeSurvey 7.13).
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { base, fixture, recordingMetadata, login, clickAction } = require('./support.cjs');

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
    const {qid, code} = fixture('shortTextQuestion', `--sid=${sid}`);
    const {page} = await login(browser, undefined, undefined, {viewport: {width: 1500, height: 1100}});
    await page.goto(`${base}/index.php/questionAdministration/edit?questionId=${qid}&tabOverviewEditor=editor`);
    await page.waitForLoadState('networkidle');

    // 1. Opening the classic editor installed both question types.
    const themes = fixture('questionThemes');
    for (const [name, title] of [['mediarecording_audio', 'Audio recording'], ['mediarecording_video', 'Video recording']]) {
      assert.ok(themes[name], `${name} is installed`);
      assert.deepEqual([themes[name].title, themes[name].type, themes[name].group, themes[name].extends], [title, 'S', 'Recordings', 'S']);
    }
    evidence.themes = themes;

    // 2. The type selector offers them in their own group; choose Video recording.
    await page.locator('#trigger_questionTypeSelector_button button').click();
    const modal = page.locator('#selector__questionTypeSelector-modal');
    await modal.waitFor({state: 'visible'});
    await modal.locator('[aria-controls="collapsible_recordings"]').click();
    const video = modal.locator('.selector__Item--select-questionTypeSelector', {hasText: 'Video recording'});
    await expect(video).toBeVisible();
    await expect(modal.locator('.selector__Item--select-questionTypeSelector', {hasText: 'Audio recording'})).toBeVisible();
    await video.click();
    await page.waitForTimeout(500);
    // The type's own preview picture (theme assets/preview.png) is shown and loads.
    const preview = modal.locator('img[src*="mediarecording_video"]');
    await expect(preview).toBeVisible();
    assert.ok(await preview.evaluate(img => img.complete && img.naturalWidth > 0), 'the preview picture loads');
    // Picture for the survey authors' guide (docs/images/create-classic-editor.png).
    await page.screenshot({path: 'test-results/create-classic-editor.png'});
    await modal.locator('.modal-footer .btn-primary, #selector__select-this-questionTypeSelector').first().click();
    await expect(page.locator('#question_theme_name')).toHaveValue('mediarecording_video');

    // 3. All recording settings are shown, "Record the answer" is not.
    const setting = name => page.locator(`[name="advancedSettings[recording][${name}]"]`);
    await page.locator('#button-collapse-Recording').click();
    await expect(setting('mrq_quality')).toBeVisible();
    await expect(setting('mrq_recording')).toBeHidden();
    await setting('mrq_quality').selectOption('high');
    await page.screenshot({path: 'test-results/question-types-settings.png'});
    await Promise.all([
      page.waitForLoadState('networkidle'),
      page.locator('#save-button-create-question').click(),
    ]);
    await expect.poll(() => fixture('attributes', `--sid=${sid}`)[code], {timeout: 15000})
      .toMatchObject({theme: 'mediarecording_video', attributes: {mrq_quality: 'high'}});

    // 4. The new editor opens the question read-only ("not supported") and keeps its type.
    const editor = await (await login(browser, undefined, undefined, {viewport: {width: 1500, height: 1100}})).page;
    // LimeSurvey 7.13 answered its settings call (questionThemeAttribute) with 500
    // for every question when a theme declared no attribute; 7.12 does not make that call.
    const failedApiCalls = [];
    editor.on('response', response => {
      if (response.url().includes('/rest/v1/') && response.status() >= 500) failedApiCalls.push(`${response.status()} ${response.url()}`);
    });
    await editor.goto(`${base}/index.php/editorLink/index?route=survey%2F${sid}`);
    await editor.waitForURL(/\/editor\//);
    await editor.waitForLoadState('networkidle');
    await editor.getByText('Please say a few words.').first().click();
    await expect(editor.getByText("This question type isn't supported in the new editor yet", {exact: false})).toBeVisible({timeout: 15000});
    await editor.screenshot({path: 'test-results/question-types-new-editor.png'});
    assert.deepEqual(failedApiCalls, [], 'the new editor\'s REST calls work with the question types installed');
    await editor.waitForTimeout(2000);
    assert.equal(fixture('attributes', `--sid=${sid}`)[code].theme, 'mediarecording_video', 'opening it in the new editor keeps the type');
    await editor.context().close();

    // 5. The question records video, and the recording is listed.
    fixture('activate', `--sid=${sid}`);
    const respondent = await (await browser.newContext({permissions: ['microphone', 'camera']})).newPage();
    const errors = [];
    respondent.on('pageerror', error => errors.push(error.message));
    await respondent.goto(`${base}/index.php/${sid}?newtest=Y&lang=en`);
    await expect(respondent.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-variant', 'videorecording');
    assert.equal(await respondent.locator('input[type=text][name^=Q]').count(), 0, 'no text field');
    const reference = await recordAndSave(respondent);
    await respondent.locator('#ls-button-submit').click();
    await respondent.waitForLoadState('networkidle');
    assert.deepEqual(errors, []);
    const field = fixture('attributes', `--sid=${sid}`)[code].field;
    const response = fixture('responses', `--sid=${sid}`).reverse().find(row => row.submitdate);
    assert.equal(response[field], reference, 'the reference is the saved answer');
    const metadata = recordingMetadata(reference);
    assert.deepEqual([metadata.survey_id, metadata.question_code, metadata.media_type, metadata.capture.preset], [String(sid), code, 'video', 'high']);
    evidence.reference = reference;

    await page.goto(`${base}/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=${sid}`);
    await expect(page.locator(`[data-mrq-recording-question="${code}"]`)).toHaveText(`${code} (Video recording, High)`);
    await expect(page.locator(`[data-mrq-recording="${reference}"]`)).toBeVisible();

    fs.mkdirSync('test-results/evidence', {recursive: true});
    fs.writeFileSync('test-results/evidence/question-types.json', JSON.stringify(evidence, null, 2));
    console.log('Classic editor: question type Video recording installed, chosen, recording and listed');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
