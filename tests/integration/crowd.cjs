// SPDX-License-Identifier: GPL-3.0-only

// A panel study at its busiest (run by scripts/test-integration.ps1): 100
// participants work through eight video questions at the same time, some of
// them re-record a take, and some send an upload twice because the answer got
// lost. Afterwards every submitted answer has exactly its own recording, on
// the Recordings page and in the ZIP, and nothing is left over.
const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { fixture, mediarecording } = support;
const SID = support.CROWD_SURVEY;
const PARTICIPANTS = Number(process.env.MRQ_TEST_PARTICIPANTS || 100);
const QUESTIONS = 8;

/** One participant; every fifth re-records, every seventh repeats an upload. */
async function participate(number) {
  const respondent = await new Respondent(SID).open();
  const answers = {};
  while (!respondent.finished()) {
    const [recorder] = respondent.recorders();
    const key = `crowd-${number}-${recorder.questionId}-${Date.now()}`;
    let reference = await respondent.record(recorder, {key});
    if (number % 7 === 0) {
      assert.equal(await respondent.record(recorder, {key}), reference, 'the repeated upload is the same recording');
    }
    if (number % 5 === 0) {
      reference = await respondent.record(recorder, {previous: reference});
    }
    answers[recorder.field] = reference;
    await respondent.send({[recorder.field]: reference});
  }
  assert.equal(Object.keys(answers).length, QUESTIONS);
  return answers;
}

(async () => {
  const started = Date.now();
  const answers = await Promise.all(Array.from({length: PARTICIPANTS}, (_, number) => participate(number + 1)));
  console.log(`${PARTICIPANTS} participants with ${QUESTIONS} videos each in ${Math.round((Date.now() - started) / 1000)} s`);
  const references = answers.flatMap(Object.values);
  assert.equal(new Set(references).size, PARTICIPANTS * QUESTIONS, 'every take has its own reference');

  const expected = {};
  for (const row of fixture('responses', `--sid=${SID}`)) {
    assert.ok(row.submitdate, `response ${row.id} is submitted`);
    for (const value of Object.values(row)) {
      if (String(value).startsWith('rec_')) expected[value] = String(row.id);
    }
  }
  assert.deepEqual(Object.keys(expected).sort(), [...references].sort(), 'LimeSurvey stored every reference once');

  const browser = await chromium.launch();
  try {
    const admin = await support.login(browser);
    const listed = {};
    for (let page = 1; page <= Math.ceil(references.length / 500); page++) {
      Object.assign(listed, await support.listedRecordings(admin, SID, `&page=${page}`));
    }
    assert.deepEqual(listed, expected, 'the Recordings page lists every take under its response');
    const names = await support.archiveNames(admin, SID);
    assert.equal(new Set(names).size, references.length + 1, 'the ZIP holds every take and the CSV index');
    assert.equal(names.filter(name => /^\d+_Q\d\.webm$/.test(name)).length, references.length, 'all named by response ID');
  } finally {
    await browser.close();
  }
  support.backdateRecordings(SID, 5);
  assert.match(mediarecording('orphans', `--sid=${SID}`), /^0 orphaned recordings/m, 'replaced takes went with the submission');
  console.log('Crowd passed');
})().catch(error => {
  console.error(error);
  process.exit(1);
});
