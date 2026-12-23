// SPDX-License-Identifier: GPL-3.0-only

// Shared set-up of the integration tests in this directory. They run against
// the disposable stack scripts/test-integration.ps1 creates, which passes its
// address and its docker compose arguments in environment variables.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');

const base = process.env.MRQ_TEST_URL || 'http://localhost:8187';
// The tests create users, delete recordings and restart services: never
// point them at anything but a local stack.
assert(/^http:\/\/localhost:[0-9]+$/.test(base), 'Integration tests are localhost-only');
const uploadUrl = process.env.MRQ_UPLOAD_URL || 'http://127.0.0.1:8188';
const adminPassword = process.env.LIMESURVEY_ADMIN_PASSWORD || 'ls7-local-admin';

// Surveys of TestFixtureCommand: without recording questions, with an audio
// and a video recording question, and with one audio question for the test
// that deactivates its survey.
const BASELINE_SURVEY = 700001;
const RECORDING_SURVEY = 700002;
const RUNS_SURVEY = 690001;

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

/** The plugin's own console command (orphans). */
const mediarecording = (...args) => limesurveyConsole('/var/www/html/upload/plugins/MediaRecordingQuestion/commands', 'mediarecording', args);

/** Stored metadata of a recording, read inside the upload-service container. */
const recordingMetadata = reference => JSON.parse(docker(['exec', '-T', 'upload-service', 'cat', `/recording-state/metadata/${reference}.json`]));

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
async function clickAction(page, action) {
  const button = page.locator(`[data-mrq-action=${action}]`);
  await button.waitFor({ state: 'visible' });
  await page.waitForFunction((element) => !element.hasAttribute('data-mrq-arming'), await button.elementHandle());
  await button.click();
}

module.exports = {
  base, uploadUrl, adminPassword, BASELINE_SURVEY, RECORDING_SURVEY, RUNS_SURVEY,
  docker, fixture, mediarecording, recordingMetadata, login, clickAction,
};
