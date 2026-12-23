// SPDX-License-Identifier: GPL-3.0-only

// The upload service fails while a study runs (run by
// scripts/test-integration.ps1): it hangs, it is down, it restarts.
// Respondents still finish, researchers see an error instead of an empty
// list, and the orphan cleanup deletes nothing it cannot check.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { base, uploadUrl, docker, fixture, mediarecording } = support;
const SID = support.CROWD_SURVEY;

async function waitForService() {
  for (let attempt = 0; attempt < 60; attempt++) {
    try {
      if ((await fetch(`${uploadUrl}/health`)).ok) return;
    } catch { /* starting */ }
    await new Promise(resolve => setTimeout(resolve, 500));
  }
  throw new Error('The upload service did not come back.');
}

/** Answer every question but the last; returns the last page's answer and all references. */
async function almostFinish() {
  const respondent = await new Respondent(SID).open();
  const references = [];
  for (let page = 1; ; page++) {
    const [recorder] = respondent.recorders();
    references.push(await respondent.record(recorder));
    const answer = {[recorder.field]: references.at(-1)};
    if (page === 8) return {respondent, answer, references};
    await respondent.send(answer);
  }
}

const submitted = () => fixture('responses', `--sid=${SID}`).filter(row => row.submitdate).length;

(async () => {
  const browser = await chromium.launch();
  try {
    const hanging = await almostFinish();
    const down = await almostFinish();
    const admin = await support.login(browser);
    const before = await support.listedRecordings(admin, SID);
    const count = submitted();

    // Hanging: connections are accepted and never answered.
    docker(['pause', 'upload-service']);
    const started = Date.now();
    await hanging.respondent.send(hanging.answer);
    const seconds = (Date.now() - started) / 1000;
    assert.ok(hanging.respondent.finished(), 'the respondent reaches the end page');
    assert.ok(seconds < 20, `the end page took ${seconds} s with eight recordings`);
    docker(['unpause', 'upload-service']);
    await waitForService();

    // Down: nobody answers the port.
    docker(['stop', 'upload-service']);
    fixture('flushCache');
    await down.respondent.send(down.answer);
    assert.ok(down.respondent.finished(), 'the respondent reaches the end page without the service');
    assert.equal(submitted(), count + 2, 'both responses are stored');
    await assert.rejects(down.respondent.upload({media: 'video', grant: 'x'}), 'nothing to upload to');

    await admin.page.goto(support.recordingsUrl(SID));
    await expect(admin.page.locator('[data-mrq-recordings-error]')).toBeVisible();
    assert.equal(await admin.page.locator('[data-mrq-recordings-empty]').count(), 0, 'an error is not an empty list');
    const zip = await admin.context.request.get(`${base}/index.php/admin/pluginhelper?sa=ajax&plugin=MediaRecordingQuestion&method=recordingsArchive&surveyId=${SID}`);
    assert.equal(zip.status(), 502, 'no empty ZIP');
    assert.throws(() => mediarecording('orphans', `--sid=${SID}`, '--hours=1', '--apply'), error => error.status === 1, 'the cleanup reports the failure');

    // Back: nothing is lost, and the cleanup deletes nothing of the two responses.
    docker(['start', 'upload-service']);
    await waitForService();
    const after = await support.listedRecordings(admin, SID);
    assert.deepEqual(Object.keys(after).sort(), Object.keys(before).sort(), 'every recording is still there');
    assert.ok(!Object.values(after).includes('–') || Object.values(before).includes('–'), 'with its response');
    support.backdateRecordings(SID, 5);
    const cleaned = mediarecording('orphans', `--sid=${SID}`, '--apply');
    for (const reference of [...hanging.references, ...down.references]) {
      assert.equal(support.recordingMetadata(reference).status, 'active', `${reference} is kept: ${cleaned}`);
    }
    console.log('Faults passed');
  } finally {
    try { docker(['unpause', 'upload-service']); } catch { /* not paused */ }
    docker(['start', 'upload-service']);
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
