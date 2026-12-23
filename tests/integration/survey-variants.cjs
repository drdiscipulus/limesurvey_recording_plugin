// SPDX-License-Identifier: GPL-3.0-only

// The same promises under every survey setting that changes how LimeSurvey
// stores or walks responses (run by scripts/test-integration.ps1; the list is
// VARIANTS in TestFixtureCommand.php). For each one, participants submit
// recordings and one leaves before the end. Then:
//   - LimeSurvey stores exactly the uploaded references;
//   - the Recordings page and the ZIP name every submitted recording by its
//     response ID;
//   - the orphan cleanup deletes the abandoned recording and nothing else,
//     while the survey runs and after it was deactivated and activated again.
const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { fixture, mediarecording, recordingMetadata } = support;
const PARTICIPANTS = 3;

/** References the cleanup would delete. */
const orphans = sid => [...mediarecording('orphans', `--sid=${sid}`).matchAll(/(rec_\S+) .*\(would delete\)/g)].map(match => match[1]);
const sorted = values => [...values].sort();

async function checkVariant(admin, name, {sid, codes, tokens}) {
  const lang = name === 'two-languages' ? 'de' : 'en';
  const codeOf = Object.fromEntries(Object.entries(codes).map(([code, field]) => [field, code]));

  const submitted = await Promise.all(Array.from({length: PARTICIPANTS}, (_, index) => new Respondent(sid, {token: tokens[index], lang}).complete()));
  for (const references of submitted) {
    assert.deepEqual(sorted(Object.keys(references)), sorted(Object.values(codes)), 'every recorder was shown and answered');
  }
  // Leaves after uploading on the first page. An access code would keep the
  // recording (the participant can return), so this one has none to use up.
  const leaver = new Respondent(sid, {token: tokens[PARTICIPANTS], lang});
  await leaver.open();
  const abandoned = await leaver.record(leaver.recorders()[0]);

  // What LimeSurvey itself reads from the response table.
  const expected = {[abandoned]: '–'};
  const files = [];
  for (const row of fixture('responses', `--sid=${sid}`)) {
    if (!row.submitdate) continue;
    for (const [field, code] of Object.entries(codeOf)) {
      expected[row[field]] = String(row.id);
      files.push(`${row.id}_${code}.webm`);
    }
  }
  const references = submitted.flatMap(Object.values);
  assert.deepEqual(sorted(Object.keys(expected)), sorted([...references, abandoned]), 'LimeSurvey stored the uploaded references');

  const assertNamed = async when => {
    assert.deepEqual(await support.listedRecordings(admin, sid), expected, `${when}: response IDs on the Recordings page`);
    const names = (await support.archiveNames(admin, sid)).filter(file => file !== 'recordings.csv' && !file.startsWith('no-response_'));
    assert.deepEqual(sorted(names), sorted(files), `${when}: file names in the ZIP`);
  };
  await assertNamed('active survey');

  support.backdateRecordings(sid, 5);
  assert.deepEqual(orphans(sid), [abandoned], 'active survey: only the abandoned recording is an orphan');

  await support.deactivate(admin, sid);
  await assertNamed('deactivated survey');
  fixture('activate', `--sid=${sid}`);
  assert.deepEqual(orphans(sid), [abandoned], 'after a new activation: only the abandoned recording is an orphan');
  mediarecording('orphans', `--sid=${sid}`, '--apply');
  assert.equal(recordingMetadata(abandoned).status, 'deleted');
  for (const reference of references) {
    assert.equal(recordingMetadata(reference).status, 'active', 'submitted recordings stay');
  }
}

(async () => {
  const variants = fixture('variants');
  const browser = await chromium.launch();
  const failures = [];
  try {
    const admin = await support.login(browser);
    for (const [name, variant] of Object.entries(variants)) {
      try {
        await checkVariant(admin, name, variant);
        console.log(`Survey variant passed: ${name}`);
      } catch (error) {
        // Check the others too: a failure in one says nothing about them.
        failures.push(name);
        console.error(`Survey variant FAILED: ${name}\n`, error);
      }
    }
  } finally {
    await browser.close();
  }
  assert.deepEqual(failures, []);
})().catch(error => {
  console.error(error.message);
  process.exit(1);
});
