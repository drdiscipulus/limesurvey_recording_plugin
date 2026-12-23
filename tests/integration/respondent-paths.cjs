// SPDX-License-Identifier: GPL-3.0-only

// Ways through a survey other than "record, save, next", in a real browser on
// a real LimeSurvey (run by scripts/test-integration.ps1): conditions, coming
// back later, a second device, a second tab, leaving in the middle of a
// recording, previews, several recorders on a page, the technical check, a
// task shown only while recording and every survey theme.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');

const { base, uploadUrl, clickAction, createSurvey, fixture, login, orphans, recordAndSave, recorderState, recordingMetadata } = support;
const recorder = (code, settings = {}, media = 'audio') => ({code, attributes: {mrq_recording: media}, settings});
const text = (code, settings = {}) => ({code, settings: {mandatory: 'N', ...settings}});
const lastResponse = sid => fixture('responses', `--sid=${sid}`).at(-1);
const answer = page => page.locator('[data-mrq-answer-field]').inputValue();

/** A page of a new participant, which must not run into script errors. */
async function participant(browser, sid, query = '&newtest=Y', viewport = {width: 1200, height: 900}) {
  const page = await (await browser.newContext({viewport})).newPage();
  page.scriptErrors = [];
  page.on('pageerror', error => page.scriptErrors.push(error.message));
  await page.goto(`${base}/index.php/${sid}?lang=en${query}`);
  await page.waitForLoadState('networkidle');
  return page;
}

async function press(page, selector) {
  await page.locator(selector).first().click();
  await page.waitForLoadState('networkidle');
}
const next = page => press(page, '#ls-button-submit');
const previous = page => press(page, '#ls-button-previous');

async function conditions(browser, sid) {
  const {SHOW, REC1, AFTER} = createSurvey({sid, survey: {format: 'A'}, pages: [[
    text('SHOW'), recorder('REC1', {relevance: 'SHOW == "yes"'}), text('AFTER', {relevance: '!is_empty(REC1)'}),
  ]]});
  const page = await participant(browser, sid);
  const root = page.locator('[data-mrq-root]');
  const show = async value => {
    await page.locator(`[name=${SHOW.field}]`).fill(value);
    await page.locator(`[name=${SHOW.field}]`).blur();
  };
  await expect(root).toBeHidden();
  await show('yes');
  await expect(root).toBeVisible();
  // Hidden in the middle of a recording: nobody could stop it.
  await clickAction(page, 'start');
  await recorderState(root, 'recording');
  await show('no');
  await recorderState(root, 'ready');
  await show('yes');
  await expect(page.locator(`[name=${AFTER.field}]`)).toBeHidden();
  const reference = await recordAndSave(page);
  await expect(page.locator(`[name=${AFTER.field}]`)).toBeVisible();
  await next(page);
  assert.equal(lastResponse(sid)[REC1.field], reference);

  // Hidden after saving: LimeSurvey drops the answer, the cleanup the file.
  const other = await participant(browser, sid);
  await other.locator(`[name=${SHOW.field}]`).fill('yes');
  await other.locator(`[name=${SHOW.field}]`).blur();
  const dropped = await recordAndSave(other);
  await other.locator(`[name=${SHOW.field}]`).fill('no');
  await other.locator(`[name=${SHOW.field}]`).blur();
  await next(other);
  assert.ok(lastResponse(sid).submitdate);
  assert.equal(lastResponse(sid)[REC1.field], null);
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [dropped]);
}

async function resumeLater(browser, sid) {
  const {REC1, REC2} = createSurvey({sid, survey: {allowsave: 'Y'}, pages: [[recorder('REC1')], [recorder('REC2')]]});
  const page = await participant(browser, sid);
  const first = await recordAndSave(page);
  await next(page);
  const second = await recordAndSave(page);
  await page.locator('header [data-bs-toggle=dropdown]').click();
  await press(page, '[data-limesurvey-submit*=saveall]');
  await page.locator('[name=savename]').fill(`participant-${sid}`);
  await page.locator('[name=savepass]').fill('local-Pass-1');
  await page.locator('[name=savepass2]').fill('local-Pass-1');
  await press(page, 'button[type=submit]:visible');

  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [], 'a saved response protects its recordings');
  const later = await participant(browser, sid, '&loadall=reload');
  await later.locator('[name=loadname]').fill(`participant-${sid}`);
  await later.locator('[name=loadpass]').fill('local-Pass-1');
  await press(later, 'button[type=submit]:visible');
  assert.equal(await answer(later), second);
  await clickAction(later, 'rerecord');
  const replacement = await recordAndSave(later);
  await next(later);
  const response = lastResponse(sid);
  assert.ok(response.submitdate);
  assert.deepEqual([response[REC1.field], response[REC2.field]], [first, replacement]);
  assert.equal(recordingMetadata(second).status, 'deleted', 'the replaced take goes at the end');
}

async function secondDevice(browser, sid) {
  const {REC1, REC2} = createSurvey({sid, tokens: 1, survey: {anonymized: 'N', tokenanswerspersistence: 'Y', alloweditaftercompletion: 'Y'}, pages: [[recorder('REC1')], [recorder('REC2')]]});
  const computer = await participant(browser, sid, '&token=code1');
  const first = await recordAndSave(computer);
  await next(computer);
  const phone = await participant(browser, sid, '&token=code1', {width: 375, height: 700});
  if (await answer(phone) !== first) await previous(phone);
  assert.equal(await answer(phone), first);
  await next(phone);
  const second = await recordAndSave(phone);
  await next(phone);
  assert.ok(lastResponse(sid).submitdate);

  // Back after the end: change one recording, keep the other.
  const again = await participant(browser, sid, '&token=code1');
  assert.equal(await answer(again), first);
  await clickAction(again, 'rerecord');
  const changed = await recordAndSave(again);
  await next(again);
  await next(again);
  const all = fixture('responses', `--sid=${sid}`);
  assert.equal(all.length, 1);
  assert.deepEqual([all[0][REC1.field], all[0][REC2.field]], [changed, second]);
  assert.deepEqual([first, changed, second].map(reference => recordingMetadata(reference).status), ['deleted', 'active', 'active']);
}

async function leavingWhileRecording(browser, sid) {
  const {REC1} = createSurvey({sid, pages: [[text('T1')], [recorder('REC1', {mandatory: 'N'})], [text('T2')]]});
  const page = await participant(browser, sid);
  page.on('dialog', dialog => dialog.accept()); // "Leave this page?"
  const root = page.locator('[data-mrq-root]');
  await next(page);
  await clickAction(page, 'start');
  await recorderState(root, 'recording');
  await next(page);
  await recorderState(root, 'recording');
  await previous(page);
  await expect(root).toHaveCount(0);
  await next(page);
  await expect(page.locator('[data-mrq-status]')).toHaveText('Your last recording was not saved. Please record again.');
  const reference = await recordAndSave(page);
  await next(page);
  await next(page);
  assert.equal(lastResponse(sid)[REC1.field], reference);
}

async function twoTabs(browser, sid) {
  const {REC1} = createSurvey({sid, pages: [[recorder('REC1')], [text('T1')]]});
  const page = await participant(browser, sid);
  const tab = await page.context().newPage();
  await tab.goto(`${base}/index.php/${sid}?lang=en`);
  const first = await recordAndSave(page);
  const second = await recordAndSave(tab);
  // LimeSurvey takes the first tab for a resubmitted page and shows it once more.
  await next(page);
  await page.locator('#bootstrap-alert-box-modal button:visible').first().click();
  await expect(page.locator('#bootstrap-alert-box-modal')).toBeHidden();
  assert.equal(await answer(page), first, 'the recording is still there');
  await next(page);
  assert.equal(lastResponse(sid)[REC1.field], first);
  await next(page);
  assert.ok(lastResponse(sid).submitdate);
  assert.equal(recordingMetadata(first).status, 'active');
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [second]);
}

async function severalRecorders(browser, sid) {
  const {REC1, REC2, REC3} = createSurvey({sid, survey: {format: 'A'}, pages: [[recorder('REC1'), recorder('REC2', {}, 'video')], [recorder('REC3')]]});
  const page = await participant(browser, sid);
  const roots = page.locator('[data-mrq-root]');
  await expect(roots).toHaveCount(3);
  // Recording in one while another one is being recorded or reviewed.
  await clickAction(page, 'start', roots.nth(0));
  await recorderState(roots.nth(0), 'recording');
  const video = await recordAndSave(page, roots.nth(1));
  await clickAction(page, 'stop', roots.nth(0));
  await recorderState(roots.nth(0), 'stopped');
  const last = await recordAndSave(page, roots.nth(2));
  await clickAction(page, 'upload', roots.nth(0));
  await recorderState(roots.nth(0), 'upload_success');
  const first = await roots.nth(0).locator('[data-mrq-answer-field]').inputValue();
  await next(page);
  const response = lastResponse(sid);
  assert.deepEqual([REC1, REC2, REC3].map(({field}) => response[field]), [first, video, last]);
}

async function previews(browser, sid) {
  const {REC1} = createSurvey({sid, active: false, pages: [[recorder('REC1')], [text('T1')]]});
  const admin = await login(browser);
  for (const address of [`previewquestion/sid/${sid}/gid/${REC1.gid}/qid/${REC1.qid}`, `previewgroup/sid/${sid}/gid/${REC1.gid}`]) {
    await admin.page.goto(`${base}/index.php/survey/index/action/${address}`);
    await recordAndSave(admin.page);
  }
  // The whole inactive survey, to its end.
  await admin.page.goto(`${base}/index.php/${sid}?newtest=Y&lang=en`);
  const reference = await recordAndSave(admin.page);
  await next(admin.page);
  await next(admin.page);
  assert.equal(await admin.page.locator('[data-mrq-root]').count(), 0);
  assert.equal((await support.listedRecordings(admin, sid))[reference], '–', 'a preview has no response');
}

async function technicalCheck(browser, sid) {
  const screenOut = `${uploadUrl}/health?panel={PASSTHRU:PROLIFIC_PID}`; // needs the survey's URL parameter
  const check = url => ({code: 'CHECK', attributes: {mrq_recording: 'audio', mrq_technical_check: '1', mrq_screenout_url: url}});
  const {CHECK} = createSurvey({sid, urlParameters: ['PROLIFIC_PID'], pages: [[check(screenOut)], [text('T1')]]});
  const passing = await participant(browser, sid);
  const reference = await recordAndSave(passing, undefined, 3500);
  await next(passing);
  await next(passing);
  assert.equal(lastResponse(sid)[CHECK.field], reference);

  const failing = await endStudyWithoutMicrophone(browser, sid);
  await failing.waitForURL(url => url.href.startsWith(uploadUrl));
  assert.equal(new URL(failing.url()).searchParams.get('panel'), 'panel-1');
  const response = lastResponse(sid);
  assert.match(response[CHECK.field], /^TECHFAIL:/);
  assert.equal(response.submitdate, null, 'a screened-out response stays incomplete');
  await failing.goto(`${base}/index.php/${sid}?lang=en`);
  assert.equal(await answer(failing), '', 'the ended session does not come back');

  // Without an address of a panel: a closing message.
  createSurvey({sid: sid + 1, pages: [[check('')], [text('T1')]]});
  const told = await endStudyWithoutMicrophone(browser, sid + 1);
  await expect(told.locator('body')).toContainText('does not meet a technical requirement of this study');
}

/** A participant of a panel whose computer has no microphone ends the study at the technical check. */
async function endStudyWithoutMicrophone(browser, sid) {
  const page = await participant(browser, sid, '&newtest=Y&PROLIFIC_PID=panel-1');
  page.on('dialog', dialog => dialog.accept()); // "The study will now end"
  await page.evaluate(() => {
    navigator.mediaDevices.getUserMedia = () => Promise.reject(new DOMException('No device', 'NotFoundError'));
  });
  await clickAction(page, 'start');
  await page.locator('.mrq__button--end-study').click();
  return page;
}

async function hiddenTask(browser, sid) {
  createSurvey({sid, pages: [[{...recorder('REC1'), text: '<p>Click Start.</p><div class="mrq-prompt">Your task</div>'}], [text('T1')]]});
  const page = await participant(browser, sid);
  const task = page.locator('.mrq-prompt');
  await expect(page.getByText('Click Start.')).toBeVisible();
  await expect(task).toBeHidden();
  await recordAndSave(page);
  await expect(task).toBeVisible();
  await next(page);
  await previous(page);
  await expect(task).toBeVisible();
}

async function themes(browser, firstSid) {
  await Promise.all(['vanilla', 'fruity', 'bootswatch', 'fruity_twentythree'].map(async (template, index) => {
    const sid = firstSid + index;
    const {REC1, REC2} = createSurvey({sid, survey: {template}, pages: [[recorder('REC1')], [recorder('REC2', {}, 'video')]]});
    const page = await participant(browser, sid, '&newtest=Y', {width: 375, height: 700});
    const references = [];
    for (let number = 0; number < 2; number++) {
      references.push(await recordAndSave(page));
      assert.ok(await page.evaluate(() => document.querySelector('[data-mrq-root]').getBoundingClientRect().right <= window.innerWidth), `${template}: fits on a phone`);
      await next(page);
    }
    const response = lastResponse(sid);
    assert.deepEqual([response[REC1.field], response[REC2.field]], references, template);
    assert.deepEqual(page.scriptErrors, [], template);
  }));
}

(async () => {
  const browser = await chromium.launch({args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream']});
  const wanted = process.argv.slice(2);
  const failures = [];
  try {
    // Side by side; ten survey IDs each, because some need several surveys.
    const scenarios = [conditions, resumeLater, secondDevice, leavingWhileRecording, twoTabs, severalRecorders, previews, technicalCheck, hiddenTask, themes];
    await Promise.all(scenarios.map(async (scenario, index) => {
      if (wanted.length && !wanted.includes(scenario.name)) return;
      try {
        await scenario(browser, 660001 + 10 * index);
        console.log(`Respondent path passed: ${scenario.name}`);
      } catch (error) {
        failures.push(scenario.name);
        console.error(`Respondent path FAILED: ${scenario.name}\n`, error);
      }
    }));
  } finally {
    await browser.close();
  }
  assert.deepEqual(failures, []);
})().catch(error => {
  console.error(error.message);
  process.exit(1);
});
