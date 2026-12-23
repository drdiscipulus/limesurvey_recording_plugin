// SPDX-License-Identifier: GPL-3.0-only

// A panel study at its busiest (run by scripts/test-integration.ps1): 100, then
// 500 participants work through eight video questions at the same time, some of
// them re-record a take, and some send an upload twice because the answer got
// lost. Afterwards every submitted answer has exactly its own recording, on
// the Recordings page and in the ZIP, and nothing is left over. At the end 800
// recordings are saved at the very same moment.
const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { docker, fixture, mediarecording } = support;
const SID = support.CROWD_SURVEY;
/** Participants at the same time, one round after the other in the same survey. */
const ROUNDS = (process.env.MRQ_TEST_PARTICIPANTS || '100,500').split(',').map(Number);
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

/** Run a step and print how long it took. */
async function timed(label, step) {
  const started = Date.now();
  const result = await step();
  console.log(`${label}: ${((Date.now() - started) / 1000).toFixed(1)} s`);
  return result;
}

/** Connections the upload service's kernel dropped because Apache's queue was full. */
function droppedConnections() {
  const [names, values] = docker(['exec', '-T', 'upload-service', 'grep', '^TcpExt:', '/proc/net/netstat'])
    .split('\n').map(line => line.trim().split(/\s+/));
  return Number(values[names.indexOf('ListenOverflows')]);
}

/** A lecture hall reaches the end of the task together: no save may be cut off. */
async function saveAtTheSameMoment() {
  const [participants, uploadsEach] = [100, 8];
  const respondents = await Promise.all(Array.from({length: participants}, () => new Respondent(SID).open()));
  const before = droppedConnections();
  await timed(`${participants * uploadsEach} uploads at the same moment`, () => Promise.all(respondents.flatMap(respondent => {
    const [recorder] = respondent.recorders();
    return Array.from({length: uploadsEach}, () => respondent.record(recorder));
  })));
  assert.equal(droppedConnections() - before, 0, 'every connection found a place in the queue');
}

(async () => {
  const references = [];
  for (const participants of ROUNDS) {
    const answers = await timed(`${participants} participants with ${QUESTIONS} videos each`,
      () => Promise.all(Array.from({length: participants}, (_, number) => participate(number + 1))));
    references.push(...answers.flatMap(Object.values));
  }
  const count = references.length;
  assert.equal(count, ROUNDS.reduce((sum, participants) => sum + participants, 0) * QUESTIONS);
  assert.equal(new Set(references).size, count, 'every take has its own reference');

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
    await timed(`Recordings page with ${count} recordings, all its pages`, async () => {
      for (let page = 1; page <= Math.ceil(count / 500); page++) {
        Object.assign(listed, await support.listedRecordings(admin, SID, `&page=${page}`));
      }
    });
    assert.deepEqual(listed, expected, 'the Recordings page lists every take under its response');
    const names = await timed('ZIP of all recordings', () => support.archiveNames(admin, SID));
    assert.equal(new Set(names).size, count + 1, 'the ZIP holds every take and the CSV index');
    assert.equal(names.filter(name => /^\d+_Q\d\.webm$/.test(name)).length, count, 'all named by response ID');
  } finally {
    await browser.close();
  }
  support.backdateRecordings(SID, 5);
  const orphans = await timed('Orphan cleanup', () => mediarecording('orphans', `--sid=${SID}`));
  assert.match(orphans, /^0 orphaned recordings/m, 'replaced takes went with the submission');
  await saveAtTheSameMoment();
  console.log('Crowd passed');
})().catch(error => {
  console.error(error);
  process.exit(1);
});
