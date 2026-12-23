// SPDX-License-Identifier: GPL-3.0-only

// Large and deactivated surveys on a real LimeSurvey 7 stack (run by
// scripts/test-integration.ps1). One survey, 600 submitted recordings:
//   - the Recordings page and the ZIP work far beyond 64 KB of list data
//     and across two pages of 500 (GitHub issue #6);
//   - after the survey is deactivated, page and ZIP still name the
//     recordings by response ID, read from LimeSurvey's archived responses;
//   - after it is activated again, the orphan cleanup keeps every recording
//     of the archived run and still finds a real orphan.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const support = require('./support.cjs');

const { base, uploadUrl, docker, fixture, mediarecording, recordingMetadata } = support;
const SID = support.RUNS_SURVEY;
const COUNT = Number(process.env.MRQ_TEST_RUN_COUNT || 600);
const orphans = (...args) => mediarecording('orphans', `--sid=${SID}`, ...args);

/** Upload one recording as a respondent who never submits. */
async function uploadOne(browser) {
  const page = await (await browser.newContext()).newPage();
  await page.goto(`${base}/index.php/${SID}?newtest=Y&lang=en`);
  await page.locator('input[type=text]').first().fill('runs-respondent');
  await page.locator('#ls-button-submit').click();
  await expect(page.locator('[data-mrq-root]').first()).toBeVisible();
  const grant = (await page.content()).match(/"authToken":"([^"]+)"/)[1];
  const form = new FormData();
  form.append('file', new Blob([fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'media', 'audio.webm'))], {type: 'audio/webm'}), 'recording.webm');
  form.append('duration_ms', '3960');
  const response = await fetch(`${uploadUrl}/api/v1/recordings`, {
    method: 'POST', body: form,
    headers: {Origin: base, Authorization: `Bearer ${grant}`, 'Idempotency-Key': `runs-${Date.now()}`},
  });
  assert.equal(response.status, 201, await response.clone().text());
  return (await response.json()).file_reference;
}

/** Backdate the upload by three days and copy it COUNT times under new references. */
function multiply(reference) {
  const script = `
    $metadata = json_decode(file_get_contents("/recording-state/metadata/${reference}.json"), true);
    $metadata["created_at"] = gmdate("c", time() - 3 * 86400);
    file_put_contents("/recording-state/metadata/${reference}.json", json_encode($metadata));
    $directory = dirname($metadata["media_path"]);
    $references = array();
    for ($number = 1; $number <= ${COUNT}; $number++) {
      $copy = $metadata;
      $copy["file_reference"] = $references[] = sprintf("rec_runs_%06d", $number);
      $copy["file_name"] = sprintf("runs_%06d.webm", $number);
      $copy["media_path"] = $directory . "/" . $copy["file_name"];
      $copy["idempotency_key"] = "runs-copy-" . $number;
      copy("/recordings/" . $metadata["media_path"], "/recordings/" . $copy["media_path"]);
      file_put_contents("/recording-state/metadata/" . $copy["file_reference"] . ".json", json_encode($copy));
    }
    echo json_encode($references);`;
  return JSON.parse(docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'php', '-r', script]));
}

/** Page and ZIP name every submitted recording by its response ID. */
async function assertNamedByResponse(admin, ids, when) {
  await admin.page.goto(support.recordingsUrl(SID, '&per_page=500&sort=response.asc'));
  assert.equal(await admin.page.locator('[data-mrq-recordings-error]').count(), 0, `${when}: the list loads`);
  await expect(admin.page.locator('[data-mrq-summary]')).toContainText(`of ${COUNT + 1} result(s)`);
  const lowest = Math.min(...ids);
  await expect(admin.page.locator('[data-mrq-recording] td:nth-child(2)').first()).toHaveText(String(lowest));
  const names = await support.archiveNames(admin, SID);
  for (const id of ids) {
    assert.ok(names.includes(`${id}_Q1.webm`), `${when}: ${id}_Q1.webm is in the ZIP`);
  }
  assert.equal(names.filter(name => name.startsWith('no-response_')).length, 1, `${when}: only the unsubmitted recording has no response`);
}

(async () => {
  const browser = await chromium.launch();
  try {
    const unsubmitted = await uploadOne(browser);
    const references = multiply(unsubmitted);
    const {ids} = fixture('submitRecordings', `--sid=${SID}`, '--code=Q1', '--pattern=rec_runs_%06d', `--count=${COUNT}`);
    assert.equal(ids.length, COUNT);

    const admin = await support.login(browser);
    await assertNamedByResponse(admin, ids, 'active survey');
    console.log(`Recordings page and ZIP with ${COUNT} recordings passed`);

    await support.deactivate(admin, SID);
    await assertNamedByResponse(admin, ids, 'deactivated survey');
    console.log('Recordings of a deactivated survey passed');

    fixture('activate', `--sid=${SID}`);
    const listed = orphans();
    assert.match(listed, new RegExp(`${unsubmitted} .*\\(would delete\\)`), listed.slice(0, 2000));
    assert.match(listed, /^1 orphaned recordings/m, 'the archived run is kept');
    orphans('--apply');
    assert.equal(recordingMetadata(unsubmitted).status, 'deleted');
    for (const reference of [references[0], references[COUNT - 1]]) {
      assert.equal(recordingMetadata(reference).status, 'active', 'recordings of archived responses stay');
    }
    console.log('Orphan cleanup after a new activation passed');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
