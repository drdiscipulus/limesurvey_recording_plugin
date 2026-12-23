// SPDX-License-Identifier: GPL-3.0-only

// Disk protection and orphan cleanup on a real LimeSurvey 7 stack (run by
// scripts/test-integration.ps1 after the recording walk):
//   - a pause threshold above the free space pauses the upload service;
//   - new participants of the recording survey get LimeSurvey's exit page,
//     participants inside or coming back continue, a survey without recording
//     questions stays open;
//   - the Recordings page shows a banner, the administrators get one mail;
//   - /health through a proxy shows the state only;
//   - after the pause everything is open again and the incident is closed;
//   - `mediarecording orphans` deletes an old recording no submitted
//     response refers to and keeps the submitted ones.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { base, uploadUrl, docker, fixture, mediarecording, recordingMetadata } = support;
const SID = support.RECORDING_SURVEY;
const orphans = (...args) => mediarecording('orphans', `--sid=${SID}`, ...args);
const UNAVAILABLE = 'This survey is temporarily unavailable.';

async function health(headers = {}) {
  const response = await fetch(`${uploadUrl}/health`, {headers});
  return response.json();
}

// Recreate the upload service with another pause threshold and wait until it reports the state.
async function restartUploadService(minFreeGb, state) {
  docker(['up', '-d', '--no-deps', '--force-recreate', 'upload-service'], {env: {MRQ_TEST_MIN_FREE_GB: minFreeGb}});
  for (let attempt = 0; attempt < 60; attempt++) {
    try {
      if ((await health()).storage?.state === state) {
        fixture('flushCache'); // the plugin caches the state for 30 seconds
        return;
      }
    } catch { /* starting */ }
    await new Promise(resolve => setTimeout(resolve, 1000));
  }
  throw new Error(`upload service did not report ${state}`);
}

async function enterSurvey(browser, sid) {
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(`${base}/index.php/${sid}?lang=en`);
  await page.waitForLoadState('networkidle');
  return {context, page};
}

async function recordFirstPage(participant) {
  await participant.open();
  const [recorder] = participant.recorders();
  return participant.send({[recorder.field]: await participant.record(recorder)});
}

/**
 * Two participants record on the first page and leave: one with an access
 * code, one with "Resume later". A second access code stays unused.
 */
async function leaveUnfinished() {
  const [codes, saved] = [support.RETURNING_SURVEY, support.RETURNING_SURVEY + 1];
  const login = {name: 'returning', password: 'local-Pass-1'};
  // Once per stack: the unfinished responses stay for the next run.
  if (fixture('exists', `--sid=${codes}`) !== 1) {
    const pages = ['REC1', 'REC2'].map(code => [{code, attributes: {mrq_recording: 'audio'}}]);
    support.createSurvey({sid: codes, tokens: 2, survey: {anonymized: 'N', tokenanswerspersistence: 'Y'}, pages});
    support.createSurvey({sid: saved, survey: {allowsave: 'Y'}, pages});
    const invited = await recordFirstPage(new Respondent(codes, {token: 'code1'}));
    assert.equal(invited.recorders().length, 1);
    const later = await recordFirstPage(new Respondent(saved));
    await later.send({}, {saveall: 'saveall'});
    await later.send({savename: login.name, savepass: login.password, savepass2: login.password}, {savesubmit: 'submit'});
  }

  return async function assertTheyMayFinish() {
    const invited = await new Respondent(codes, {token: 'code1'}).open();
    assert.equal(invited.recorders().length, 1, 'an access code with an unfinished response continues');
    const unused = await new Respondent(codes, {token: 'code2'}).open();
    assert.ok(unused.text().includes(UNAVAILABLE), 'a new participant with an access code has to wait');
    const back = new Respondent(saved);
    await back.load(`${base}/index.php/${saved}?loadall=reload&lang=en`);
    await back.send({loadname: login.name, loadpass: login.password}, {loadall: 'reload'});
    assert.equal(back.recorders().length, 1, `a response saved with "Resume later" continues: ${back.text().slice(0, 300)}`);
  };
}

// Administrator, and the Recordings page URL from the Responses page link.
async function login(browser) {
  const {context, page} = await support.login(browser);
  await page.goto(`${base}/index.php/responses/browse?surveyId=${SID}`);
  const href = await page.locator('#mrq-recordings-link').getAttribute('href');
  return {context, page, recordingsUrl: new URL(href, base).href};
}

(async () => {
  const browser = await chromium.launch({args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream']});
  try {
    // Mails: capture what LimeSurvey's mail() transport hands to sendmail (test container only).
    docker(['exec', '-T', '-u', '0', 'limesurvey', 'sh', '-c',
      'printf "#!/bin/sh\\ncat >> /tmp/mrq-mails.log\\necho ===END=== >> /tmp/mrq-mails.log\\n" > /usr/sbin/sendmail && chmod 755 /usr/sbin/sendmail && rm -f /tmp/mrq-mails.log']);
    fixture('storageIncident', '--clear=1');
    await restartUploadService('5', 'ok');

    // Participant A is inside (recording page) before the pause.
    const inside = await enterSurvey(browser, SID);
    await inside.page.locator('input[type=text]').first().fill('inside-before-pause');
    await inside.page.locator('#ls-button-submit').click();
    await expect(inside.page.locator('[data-mrq-root]').first()).toBeVisible();

    const assertTheyMayFinish = await leaveUnfinished();

    await restartUploadService('100000', 'paused');
    const proxied = await health({'X-Forwarded-For': '203.0.113.9'});
    assert.equal(proxied.storage, undefined, 'through a proxy /health shows no disk state');
    assert.equal(proxied.warnings, undefined, 'through a proxy /health shows no configuration warnings');
    const internal = await health();
    assert.ok(internal.storage.free_bytes > 0 && internal.storage.pause_below_bytes === 100000 * 1e9, 'internal callers get the numbers');

    const fresh = await enterSurvey(browser, SID);
    await expect(fresh.page.locator('body')).toContainText(UNAVAILABLE);
    await expect(fresh.page.locator('body')).toContainText('Nothing has been recorded or saved.');
    assert.equal(await fresh.page.locator('#ls-button-submit').count(), 0, 'no way into the survey');
    const second = await enterSurvey(browser, SID);
    await expect(second.page.locator('body')).toContainText(UNAVAILABLE);

    await inside.page.reload();
    await inside.page.waitForLoadState('networkidle');
    if (!(await inside.page.locator('[data-mrq-root]').count())) {
      console.error(inside.page.url(), (await inside.page.locator('body').innerText()).slice(0, 800));
    }
    await expect(inside.page.locator('[data-mrq-root]').first()).toBeVisible();
    assert.ok(!(await inside.page.content()).includes(UNAVAILABLE), 'a participant already inside continues');
    // A plain GET with the running session (for example the survey link opened again) also continues.
    await inside.page.goto(`${base}/index.php/${SID}`);
    await expect(inside.page.locator('[data-mrq-root]').first()).toBeVisible();

    const baseline = await enterSurvey(browser, support.BASELINE_SURVEY);
    assert.ok(!(await baseline.page.content()).includes(UNAVAILABLE), 'surveys without recording questions stay open');

    const admin = await login(browser);
    await admin.page.goto(admin.recordingsUrl);
    const banner = admin.page.locator('[data-mrq-storage="paused"]');
    await expect(banner).toBeVisible();
    await expect(banner).toContainText('participants are admitted again above 100000.0 GB');

    const mails = docker(['exec', '-T', 'limesurvey', 'sh', '-c', 'cat /tmp/mrq-mails.log 2>/dev/null || true']);
    const sent = mails.split('===END===').filter(mail => mail.includes('X-messagetype: mediarecording_storage'));
    assert.equal(sent.length, 1, `one mail per address and incident (survey and site admin are the same here): ${mails}`);
    assert.match(sent[0], /^To: \S+@\S+/m);
    assert.match(sent[0], /^From: .*\S+@\S+/m);
    assert.match(sent[0], /pause below 100000\.0 GB/);
    assert.match(sent[0], new RegExp(`Noticed in survey ${SID} `));
    const incident = fixture('storageIncident').incident;
    assert.ok(incident && incident.notified.includes('site') && incident.notified.includes(`survey:${SID}`), JSON.stringify(incident));

    // Participants who come back to an unfinished response continue too.
    await assertTheyMayFinish();

    await restartUploadService('5', 'ok');
    const after = await enterSurvey(browser, SID);
    await expect(after.page.locator('#ls-button-submit')).toBeVisible();
    await admin.page.goto(admin.recordingsUrl);
    await expect(admin.page.locator('[data-mrq-recordings-table], [data-mrq-recordings-empty]').first()).toBeVisible();
    assert.equal(await admin.page.locator('[data-mrq-storage]').count(), 0, 'no banner after the pause');
    assert.equal(fixture('storageIncident').incident, null, 'ok closes the incident');
    console.log('Storage pause passed');

    // Orphans: participant C uploads, never submits; the upload is backdated three days.
    const leaver = await new Respondent(SID).open();
    await leaver.send(leaver.words());
    const orphan = await leaver.record(leaver.recorders()[0]);
    support.backdateRecordings(SID, 3);

    const submitted = fixture('responses', `--sid=${SID}`).filter(row => row.submitdate)
      .flatMap(row => Object.values(row)).filter(value => typeof value === 'string' && value.startsWith('rec_'));
    assert.ok(submitted.length > 0, 'the walk left submitted recordings');
    const dryRun = orphans();
    assert.match(dryRun, new RegExp(`${orphan} .*\\(would delete\\)`), dryRun);
    for (const reference of submitted) {
      assert.ok(!dryRun.includes(reference), `submitted ${reference} is kept`);
    }
    const statusOf = reference => recordingMetadata(reference).status;
    const before = submitted.map(statusOf); // the Recordings page test deleted some of them on purpose
    const applied = orphans('--apply');
    assert.match(applied, new RegExp(`${orphan} .* deleted`), applied);
    assert.equal(statusOf(orphan), 'deleted');
    assert.deepEqual(submitted.map(statusOf), before, 'submitted recordings are untouched');
    for (const reference of submitted) {
      assert.ok(!applied.includes(reference), `submitted ${reference} is not deleted`);
    }
    assert.match(orphans('--hours=0'), /switched off/);
    console.log('Orphan cleanup passed');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
