// SPDX-License-Identifier: GPL-3.0-only

// What survey authors do with responses in LimeSurvey, and what that means
// for the recordings (run by scripts/test-integration.ps1): a second
// activation, importing archived responses, deleting a response, a full
// quota, deleting the survey. The Recordings page must always name the right
// response, and the orphan cleanup must only take what no response needs.
const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { base, adminPost, createSurvey, fixture, listedRecordings, orphans, recordingMetadata } = support;
const recorder = code => ({code, attributes: {mrq_recording: 'audio'}});
const responses = sid => fixture('responses', `--sid=${sid}`);
/** Participants one after the other; returns their references of question field. */
async function submit(sid, field, count) {
  const references = [];
  for (let number = 0; number < count; number++) references.push((await new Respondent(sid).complete())[field]);
  return references;
}
/** reference => response ID, as LimeSurvey's response table has it. */
const stored = (sid, field) => Object.fromEntries(responses(sid).map(row => [row[field], String(row.id)]));

async function secondActivation(admin, sid) {
  const {REC1: {field}} = createSurvey({sid, pages: [[recorder('REC1')]]});
  await submit(sid, field, 2);
  const pilot = stored(sid, field);
  await support.deactivate(admin, sid);
  fixture('activate', `--sid=${sid}`);
  assert.deepEqual(await listedRecordings(admin, sid), pilot, 'before the first new response');
  await submit(sid, field, 1);
  const main = stored(sid, field);
  assert.deepEqual(await listedRecordings(admin, sid), {...pilot, ...main}, 'both activations keep their response IDs');
  const files = [...Object.values(pilot), ...Object.values(main)].map(id => `${id}_REC1.webm`);
  assert.deepEqual((await support.archiveNames(admin, sid)).sort(), [...files, 'recordings.csv'].sort());

  // Import the pilot's responses: LimeSurvey gives them new IDs.
  const importRoute = `admin/dataentry/sa/import/surveyid/${sid}`;
  await admin.page.goto(`${base}/index.php/${importRoute}`);
  const table = await admin.page.locator('select[name=table] option[value*=old_responses]').getAttribute('value');
  await adminPost(admin, importRoute, {table, preserveIDs: '0', insertmethod: 'skip', ok: 'ok'});
  const imported = stored(sid, field);
  assert.equal(Object.keys(imported).length, 3, 'LimeSurvey imported the responses');
  assert.notEqual(imported[Object.keys(pilot)[0]], pilot[Object.keys(pilot)[0]]);
  assert.deepEqual(await listedRecordings(admin, sid), imported, 'after the import');
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), []);
}

async function repeatedResponseIds(admin, sid) {
  const {REC1: {field}} = createSurvey({sid, pages: [[recorder('REC1')]]});
  const [pilot] = await submit(sid, field, 1);
  await support.deactivate(admin, sid);
  fixture('activate', `--sid=${sid}`, '--firstId=1');
  const [main] = await submit(sid, field, 1);
  assert.deepEqual(await listedRecordings(admin, sid), {[pilot]: '–', [main]: '1'}, 'one number never stands for two participants');
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [], 'the archived response still protects its recording');
}

async function deletedResponse(admin, sid) {
  const {REC1: {field}} = createSurvey({sid, pages: [[recorder('REC1')]]});
  const [deleted, kept] = await submit(sid, field, 2);
  const ids = stored(sid, field);
  await adminPost(admin, `responses/deleteSingle?surveyId=${sid}&responseId=${ids[deleted]}`, {});
  assert.deepEqual(await listedRecordings(admin, sid), {[deleted]: '–', [kept]: ids[kept]});
  assert.deepEqual(orphans(sid), [], 'not before the waiting time is over');
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [deleted]);
}

async function fullQuota(admin, sid) {
  const questions = createSurvey({sid, fullQuota: 'ASK', survey: {datestamp: 'N'}, pages: [[recorder('REC1')], [{code: 'ASK', settings: {type: 'Y'}}], [recorder('REC2')]]});
  const participant = await new Respondent(sid).open();
  const reference = await participant.record(participant.recorders()[0]);
  await participant.send({[questions.REC1.field]: reference});
  await participant.send({[questions.ASK.field]: 'Y'});
  assert.match(participant.text(), /The quota is full/);
  assert.equal(responses(sid)[0].submitdate, null, 'LimeSurvey does not submit the response');
  assert.deepEqual(await listedRecordings(admin, sid), {[reference]: String(responses(sid)[0].id)});
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [reference], 'a full quota is no submitted response');
}

async function stillInside(admin, sid) {
  const {REC1: {field}} = createSurvey({sid, survey: {datestamp: 'Y'}, pages: [[recorder('REC1')], [recorder('REC2')]]});
  const participant = await new Respondent(sid).open();
  await participant.send({[field]: await participant.record(participant.recorders()[0])});
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [], 'the response was changed a moment ago');
}

async function exitAndClear(admin, sid) {
  const {REC1: {field}} = createSurvey({sid, pages: [[recorder('REC1')], [recorder('REC2')]]});
  const participant = await new Respondent(sid).open();
  const reference = await participant.record(participant.recorders()[0]);
  await participant.send({[field]: reference});
  await participant.send({}, {clearall: 'clearall', 'confirm-clearall': 'confirm'});
  assert.deepEqual(responses(sid), [], 'LimeSurvey deletes the response');
  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [reference]);
}

async function deletedSurvey(admin, sid) {
  const {REC1: {field}} = createSurvey({sid, pages: [[recorder('REC1')]]});
  const [reference] = await submit(sid, field, 1);
  await adminPost(admin, `surveyAdministration/delete?surveyid=${sid}`, {delete: 'yes'});
  assert.equal(fixture('exists', `--sid=${sid}`), 0);
  const page = await admin.page.goto(support.recordingsUrl(sid));
  assert.equal(page.status(), 404, 'no Recordings page without a survey');
  support.mediarecording('orphans', '--apply');
  assert.equal(recordingMetadata(reference).status, 'active', 'stays until the retention period ends');
}

(async () => {
  const browser = await chromium.launch();
  const failures = [];
  try {
    const admin = await support.login(browser);
    let sid = 670001;
    for (const scenario of [secondActivation, repeatedResponseIds, deletedResponse, fullQuota, stillInside, exitAndClear, deletedSurvey]) {
      try {
        await scenario(admin, sid);
        console.log(`Response changes passed: ${scenario.name}`);
      } catch (error) {
        failures.push(scenario.name);
        console.error(`Response changes FAILED: ${scenario.name}\n`, error);
      }
      sid++;
    }
  } finally {
    await browser.close();
  }
  assert.deepEqual(failures, []);
})().catch(error => {
  console.error(error.message);
  process.exit(1);
});
