// SPDX-License-Identifier: GPL-3.0-only

// Replaced takes on a real LimeSurvey 7 stack (run by scripts/test-integration.ps1):
// a respondent records an answer, records it again, and submits the survey.
// Before the submit both takes exist (the first only as "superseded" and not
// listed); after the submit only the take in the saved answer is left.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { base, uploadUrl, recordingMetadata: metadataOf, login, RECORDING_SURVEY: SID } = require('./support.cjs');
const media = kind => fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'media', `${kind}.webm`));

async function upload(grant, kind, previous = '') {
  const form = new FormData();
  form.append('file', new Blob([media(kind)], {type: `${kind}/webm`}), 'recording.webm');
  form.append('duration_ms', '3960');
  if (previous) form.append('previous_file_reference', previous);
  const response = await fetch(`${uploadUrl}/api/v1/recordings`, {
    method: 'POST', body: form,
    headers: {Origin: base, Authorization: `Bearer ${grant}`, 'Idempotency-Key': `take-${crypto.randomBytes(6).toString('hex')}`},
  });
  const body = await response.json();
  assert.equal(response.status, 201, JSON.stringify(body));
  return body.file_reference;
}

(async () => {
  const browser = await chromium.launch({args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream']});
  try {
    const page = await (await browser.newContext()).newPage();
    await page.goto(`${base}/index.php/${SID}?newtest=Y&lang=en`);
    await page.locator('input[type=text]').first().fill('rerecord-respondent');
    await page.locator('#ls-button-submit').click();
    await expect(page.locator('[data-mrq-root]').first()).toBeVisible();

    // Each page: answer its recording questions through the upload API with the
    // page's own grants (claims qid, med); the audio answer is recorded twice.
    const claims = grant => JSON.parse(Buffer.from(grant.split('.')[1], 'base64url').toString());
    let first = '';
    let final = '';
    let audioQid = '';
    for (let pageNumber = 0; pageNumber < 5 && await page.locator('[data-mrq-answer-field]').count(); pageNumber++) {
      const grants = new Map([...(await page.content()).matchAll(/"authToken":"([^"]+)"/g)].map(match => [String(claims(match[1]).qid), match[1]]));
      const answers = {};
      for (const field of await page.locator('[data-mrq-answer-field]').evaluateAll(nodes => nodes.map(node => node.name))) {
        const qid = field.match(/(?:^Q|X)(\d+)$/)[1];
        const grant = grants.get(qid);
        const med = claims(grant).med;
        if (med === 'audio' && !first) {
          audioQid = qid;
          first = await upload(grant, 'audio');
          final = await upload(grant, 'audio', first); // recorded again
          assert.equal(metadataOf(first).status, 'superseded', 'before the submit the replaced take still exists');
          answers[field] = final;
        } else {
          answers[field] = await upload(grant, med);
        }
      }
      await page.evaluate(values => {
        for (const [name, value] of Object.entries(values)) {
          const input = document.querySelector(`[data-mrq-answer-field][name="${name}"]`);
          input.value = value;
          input.dispatchEvent(new Event('change', {bubbles: true}));
        }
      }, answers);
      await page.locator('#ls-button-submit').click();
      await page.waitForLoadState('networkidle');
      if (first) {
        assert.equal(metadataOf(first).status, 'superseded', 'saving a page alone deletes nothing');
      }
    }
    assert.ok(first && final, 'an audio question was answered twice');
    await page.locator('input[type=text]').first().fill('finished');
    await page.locator('#ls-button-submit').click();
    await page.waitForLoadState('networkidle');
    assert.match(await page.locator('body').innerText(), /saved|completed|Thank you/i);

    const replaced = metadataOf(first);
    assert.equal(replaced.status, 'deleted', 'the replaced take is deleted when the response is submitted');
    assert.equal(replaced.deleted_because_replaced_by, final);
    assert.equal(metadataOf(final).status, 'active', 'the take in the answer stays');
    console.log('Replaced takes: deleted on submit, final take kept');

    // Authors see the real retention period (7 days in this stack) in the classic editor.
    const {page: admin} = await login(browser);
    await admin.goto(`${base}/index.php/questionAdministration/edit?questionId=${audioQid}`);
    await admin.waitForLoadState('networkidle');
    await expect(admin.locator('body')).toContainText('Recordings are deleted automatically 7 days after upload.');
    console.log('Retention notice in the classic question editor');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
