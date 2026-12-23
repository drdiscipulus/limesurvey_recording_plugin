// SPDX-License-Identifier: GPL-3.0-only

// Shared set-up of the integration tests in this directory. They run against
// the disposable stack scripts/test-integration.ps1 creates, which passes its
// address and its docker compose arguments in environment variables.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { expect } = require('@playwright/test');

const base = process.env.MRQ_TEST_URL || 'http://localhost:8187';
// The tests create users, delete recordings and restart services: never
// point them at anything but a local stack.
assert(/^http:\/\/localhost:[0-9]+$/.test(base), 'Integration tests are localhost-only');
const uploadUrl = process.env.MRQ_UPLOAD_URL || 'http://127.0.0.1:8188';
const adminPassword = process.env.LIMESURVEY_ADMIN_PASSWORD || 'ls7-local-admin';

// Surveys of TestFixtureCommand: without recording questions, with an audio
// and a video recording question, with one audio question for the test that
// deactivates its survey, with eight video questions for the crowd, and with
// one question per quality preset.
const BASELINE_SURVEY = 700001;
const RECORDING_SURVEY = 700002;
const RUNS_SURVEY = 690001;
const CROWD_SURVEY = 690002;
const SIZES_SURVEY = 690003;
// Created by storage-pause.cjs itself, with the next number.
const RETURNING_SURVEY = 690004;

function composeArgs() {
  const args = JSON.parse(process.env.MRQ_TEST_COMPOSE_ARGS || '[]');
  assert(args.includes('compose'), 'Run through scripts/test-integration.ps1');
  return args;
}

/**
 * `docker compose ...` for the test stack; returns trimmed stdout.
 * `input` is passed to stdin (binary output then stays a Buffer until trimmed
 * as text), `env` adds variables for compose interpolation.
 */
function docker(args, {input, env} = {}) {
  const output = execFileSync('docker', [...composeArgs(), ...args], {
    encoding: input === undefined ? 'utf8' : undefined,
    input,
    env: env ? {...process.env, ...env} : process.env,
    maxBuffer: 256 * 1024 * 1024, // Node's 1 MB is too little for thousands of recordings
  });
  return output.toString().trim();
}

/** LimeSurvey console command in the LimeSurvey container. */
function limesurveyConsole(commandDirectory, command, args) {
  return docker(['exec', '-T', '-e', `YII_CONSOLE_COMMANDS=${commandDirectory}`, 'limesurvey',
    'php', 'application/commands/console.php', command, ...args]);
}

/** An action of tests/integration/TestFixtureCommand.php; its output is JSON. */
const fixture = (...args) => JSON.parse(limesurveyConsole('/workspace/tests/integration', 'testfixture', args));

/**
 * Create and activate a survey from a description, see actionSurvey in
 * TestFixtureCommand.php; returns question code => {qid, gid, field}.
 */
const createSurvey = spec => fixture('survey', `--spec=${Buffer.from(JSON.stringify(spec)).toString('base64')}`);

/** The plugin's own console command (orphans). */
const mediarecording = (...args) => limesurveyConsole('/var/www/html/upload/plugins/MediaRecordingQuestion/commands', 'mediarecording', args);

/** Stored metadata of a recording, read inside the upload-service container. */
const recordingMetadata = reference => JSON.parse(docker(['exec', '-T', 'upload-service', 'cat', `/recording-state/metadata/${reference}.json`]));

/** References the orphan cleanup would delete. */
const orphans = sid => [...mediarecording('orphans', `--sid=${sid}`).matchAll(/(rec_\S+) .*\(would delete\)/g)].map(match => match[1]);

/** Set the upload time of every recording of a survey back by some days. */
function backdateRecordings(sid, days) {
  docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'php', '-r', `
    foreach (glob("/recording-state/metadata/*.json") as $file) {
      $metadata = json_decode(file_get_contents($file), true);
      if ($metadata["survey_id"] === "${sid}") {
        $metadata["created_at"] = gmdate("c", time() - ${days} * 86400);
        file_put_contents($file, json_encode($metadata));
      }
    }`]);
}

/** URL of a survey's Recordings page; query is appended ("&per_page=500"). */
const recordingsUrl = (sid, query = '') => `${base}/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=${sid}${query}`;

/** One page of up to 500 recordings as data: reference => response ID as shown ('–' without one). */
async function listedRecordings(admin, sid, query = '') {
  await admin.page.goto(recordingsUrl(sid, `&per_page=500${query}`));
  assert.equal(await admin.page.locator('[data-mrq-recordings-error]').count(), 0, `survey ${sid}: the list loads`);
  return Object.fromEntries(await admin.page.locator('[data-mrq-recording]').evaluateAll(rows => rows.map(row => [
    row.getAttribute('data-mrq-recording'), row.querySelector('td:nth-child(2)').textContent.trim(),
  ])));
}

/** A ZIP of recordings, read by PHP's own zip extension: {hashes: file name => SHA-256, csv: recordings.csv}. */
function readZip(bytes) {
  const script = '$f=tempnam(sys_get_temp_dir(),"z");copy("php://stdin",$f);$z=new ZipArchive;'
    + 'if($z->open($f,ZipArchive::CHECKCONS)!==true){exit(1);}$o=[];for($i=0;$i<$z->numFiles;$i++){'
    + '$h=hash_init("sha256");hash_update_stream($h,$z->getStreamIndex($i));$o[$z->getNameIndex($i)]=hash_final($h);}'
    + 'unlink($f);echo json_encode(["hashes"=>$o,"csv"=>$z->getFromName("recordings.csv")]);';
  return JSON.parse(docker(['exec', '-T', 'limesurvey', 'php', '-r', script], {input: bytes}));
}

/** The ZIP of all recordings: file name => SHA-256. */
async function archiveHashes(admin, sid) {
  const archive = await admin.context.request.get(`${base}/index.php/admin/pluginhelper?sa=ajax&plugin=MediaRecordingQuestion&method=recordingsArchive&surveyId=${sid}`, {timeout: 120000});
  assert.equal(archive.status(), 200, 'ZIP of all recordings');
  return readZip(await archive.body()).hashes;
}

/** File names in the ZIP of all recordings. */
const archiveNames = async (admin, sid) => Object.keys(await archiveHashes(admin, sid));

/** Send a form of LimeSurvey's admin interface, as its own pages do. */
async function adminPost(admin, route, fields) {
  const csrf = decodeURIComponent((await admin.context.cookies()).find(cookie => cookie.name === 'YII_CSRF_TOKEN')?.value || '');
  const response = await admin.context.request.post(`${base}/index.php/${route}`, {form: {YII_CSRF_TOKEN: csrf, ...fields}});
  assert.equal(response.status(), 200, `LimeSurvey answered ${route}`);
  return response;
}

/** Deactivate a survey with LimeSurvey's own page, which archives its responses. */
async function deactivate(admin, sid) {
  const response = await adminPost(admin, `surveyAdministration/deactivate?surveyid=${sid}`, {ok: 'Y'});
  assert.match(await response.text(), new RegExp(`old_responses_${sid}_\\d+`), 'the responses are archived');
}

/**
 * Log in to LimeSurvey's admin interface in a new browser context.
 *
 * @returns {Promise<{context, page}>}
 */
async function login(browser, user = 'admin', password = adminPassword, contextOptions = {}) {
  const context = await browser.newContext(contextOptions);
  const page = await context.newPage();
  await page.goto(`${base}/index.php/admin/authentication/sa/login`);
  await page.locator('#user').fill(user);
  await page.locator('#password').fill(password);
  await page.locator('[name=login_submit]').click();
  await page.waitForLoadState('networkidle');
  assert.equal(await page.locator('#user').count(), 0, `${user} logged in`);
  return {context, page};
}

/**
 * Click a recorder button like a respondent: a button that has just appeared
 * ignores pointer clicks for a moment (touch safety, issue #2), so wait
 * until it accepts them.
 */
async function clickAction(page, action, recorder = page.locator('[data-mrq-root]')) {
  const button = recorder.locator(`[data-mrq-action=${action}]`);
  await button.waitFor({ state: 'visible' });
  await page.waitForFunction((element) => !element.hasAttribute('data-mrq-arming'), await button.elementHandle());
  await button.click();
}

/** Wait for a state of the recorder, for example "recording" or "upload_success". */
const recorderState = (recorder, state) => expect(recorder).toHaveAttribute('data-mrq-state', state, {timeout: 15000});

/** Record (about a second by default) and save it; returns the reference in the answer field. */
async function recordAndSave(page, recorder = page.locator('[data-mrq-root]'), durationMs = 1300) {
  await clickAction(page, 'start', recorder);
  await recorderState(recorder, 'recording');
  await page.waitForTimeout(durationMs);
  await clickAction(page, 'stop', recorder);
  await recorderState(recorder, 'stopped');
  const uploaded = page.waitForResponse(response => response.url().includes('/api/v1/recordings') && response.request().method() === 'POST');
  await clickAction(page, 'upload', recorder);
  assert.equal((await uploaded).status(), 201);
  await recorderState(recorder, 'upload_success');
  const reference = await recorder.locator('[data-mrq-answer-field]').inputValue();
  assert.match(reference, /^rec_s1_/);
  return reference;
}

module.exports = {
  base, uploadUrl, adminPassword, BASELINE_SURVEY, RECORDING_SURVEY, RUNS_SURVEY, CROWD_SURVEY, SIZES_SURVEY, RETURNING_SURVEY,
  docker, fixture, createSurvey, mediarecording, recordingMetadata, login, clickAction, recorderState, recordAndSave,
  orphans, backdateRecordings, recordingsUrl, listedRecordings, readZip, archiveHashes, archiveNames, adminPost, deactivate,
};
