// SPDX-License-Identifier: GPL-3.0-only

// Starts and seeds the local Recordings page demo (see docker-compose.yml here):
// plugin, an example survey with two audio questions, a reader and
// an outsider account, 62 real WebM recordings from 31 fake respondents (30
// completed responses, one upload never saved), some uploaded long ago so the
// deletion warning shows. Safe to run again: seeding happens once.
//   node dev/recordings-demo/seed.cjs [--no-open]
const { chromium } = require('@playwright/test');
const { execFileSync, spawn } = require('node:child_process');
const crypto = require('node:crypto');
const path = require('node:path');

// MRQ_DEMO_PROJECT / MRQ_DEMO_LIMESURVEY_IMAGE: a second demo next to an existing one, e.g. on another LimeSurvey version.
const compose = ['compose', '-f', path.join(__dirname, 'docker-compose.yml'), ...(process.env.MRQ_DEMO_PROJECT ? ['-p', process.env.MRQ_DEMO_PROJECT] : [])];
const BASE = 'http://localhost:8180';
const UPLOAD = 'http://localhost:8181';
const SECRET = 'local-recordings-demo-only-synthetic-secret-2026';
const PASSWORDS = {admin: 'demo-admin-pass', reader: 'demo-reader-pass', outsider: 'demo-outsider-pass'};
const DAY = 86400000;

const docker = (args, options = {}) => (execFileSync('docker', [...compose, ...args], {encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'], ...options}) || '').trim();
const demo = (args, input) => docker(['exec', '-T', '-e', 'YII_CONSOLE_COMMANDS=/workspace/dev/recordings-demo', 'limesurvey',
  'php', 'application/commands/console.php', 'recordingsdemo', ...args], input ? {input} : {});
const b64 = value => Buffer.from(value).toString('base64url');

function uploadGrant(sid, question, code, media, preset = 'standard') {
  const now = Math.floor(Date.now() / 1000);
  const claims = {iss: 'MediaRecordingQuestion', ver: 2, iat: now, exp: now + 600, jti: b64(crypto.randomBytes(16)),
    sid: String(sid), qid: String(question), qcode: code, med: media, sub: b64(crypto.randomBytes(32)), qp: preset};
  const unsigned = `${b64(JSON.stringify({alg: 'HS256', typ: 'MRQ'}))}.${b64(JSON.stringify(claims))}`;
  return `${unsigned}.${crypto.createHmac('sha256', SECRET).update(unsigned).digest('base64url')}`;
}

async function waitFor(url, test) {
  for (let attempt = 0; attempt < 120; attempt++) {
    try {
      const response = await fetch(url);
      if (test(response, await response.text())) return;
    } catch (error) { /* not up yet */ }
    await new Promise(resolve => setTimeout(resolve, 3000));
  }
  throw new Error(`${url} did not become ready`);
}

/** Real WebM clips from Chromium's fake microphone (a beep) or camera, 2 to 8 seconds long. */
async function recordClips(media = 'audio') {
  const browser = await chromium.launch({args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream']});
  const page = await (await browser.newContext({permissions: ['microphone', 'camera']})).newPage();
  await page.goto(`${BASE}/index.php/admin/authentication/sa/login`);
  const clips = [];
  for (const seconds of [2, 4, 6, 8]) {
    const base64 = await page.evaluate(async ([ms, video]) => {
      const stream = await navigator.mediaDevices.getUserMedia({audio: true, video});
      const recorder = new MediaRecorder(stream, {mimeType: video ? 'video/webm;codecs=vp8,opus' : 'audio/webm;codecs=opus'});
      const chunks = [];
      recorder.ondataavailable = event => event.data.size && chunks.push(event.data);
      const stopped = new Promise(resolve => { recorder.onstop = resolve; });
      recorder.start(250);
      await new Promise(resolve => setTimeout(resolve, ms));
      recorder.stop();
      await stopped;
      stream.getTracks().forEach(track => track.stop());
      const bytes = new Uint8Array(await new Blob(chunks).arrayBuffer());
      let binary = '';
      bytes.forEach(byte => { binary += String.fromCharCode(byte); });
      return btoa(binary);
    }, [seconds * 1000, media === 'video']);
    clips.push({bytes: Buffer.from(base64, 'base64'), durationMs: seconds * 1000});
  }
  await browser.close();
  return clips;
}

async function upload(sid, question, code, clip, media = 'audio', capture = null) {
  const form = new FormData();
  form.append('file', new Blob([clip.bytes], {type: `${media}/webm`}), 'recording.webm');
  form.append('duration_ms', String(clip.durationMs));
  if (capture) form.append('capture', JSON.stringify(capture));
  const response = await fetch(`${UPLOAD}/api/v1/recordings`, {method: 'POST', body: form, headers: {
    Authorization: `Bearer ${uploadGrant(sid, question, code, media, capture && capture.preset ? capture.preset : 'standard')}`, Origin: BASE, 'Idempotency-Key': `demo-${crypto.randomUUID()}`,
  }});
  const body = await response.json();
  if (response.status !== 201) throw new Error(`upload failed: ${JSON.stringify(body)}`);
  return body.file_reference;
}

/** Move a recording's upload time into the past (the demo's only state edit). */
function backdate(reference, createdAt) {
  const file = `/recording-state/metadata/${reference}.json`;
  const metadata = JSON.parse(docker(['exec', '-T', 'upload-service', 'cat', file]));
  metadata.created_at = createdAt.toISOString().replace(/\.\d{3}Z$/, '+00:00');
  docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'sh', '-c', `cat > ${file}`], {input: JSON.stringify(metadata, null, 4)});
}

(async () => {
  docker(['up', '-d', '--build'], {stdio: 'inherit'});
  await waitFor(`${BASE}/index.php/admin/authentication/sa/login`, (response, body) => response.status === 200 && body.includes('login_submit'));
  await waitFor(`${UPLOAD}/health`, response => response.status === 200);
  console.log(demo(['install']));
  const survey = JSON.parse(demo(['survey']));
  console.log(demo(['users', `--readerPassword=${PASSWORDS.reader}`, `--outsiderPassword=${PASSWORDS.outsider}`]));

  const seeded = docker(['exec', '-T', 'upload-service', 'sh', '-c', 'test -f /recording-state/demo-seeded && echo yes || echo no']);
  if (seeded !== 'yes') {
    const clips = await recordClips();
    const now = Date.now();
    // Days since upload; four recordings are close to the 60-day limit (highlighted).
    const ageDays = index => [59, 57, 56, 54][index] ?? (index % 40) + 1;
    const responses = [];
    let counter = 0;
    for (let respondent = 1; respondent <= 31; respondent++) {
      const row = {};
      let latest = 0;
      for (const code of ['AUDIO1', 'AUDIO2']) {
        const reference = await upload(survey.sid, survey.questions[code].qid, code, clips[counter % clips.length]);
        const createdAt = new Date(now - ageDays(counter) * DAY - (counter % 24) * 3600000);
        backdate(reference, createdAt);
        latest = Math.max(latest, createdAt.getTime());
        row[code] = reference;
        counter++;
      }
      // The last respondent recorded but never submitted the survey: its recordings belong to no response.
      if (respondent < 31) {
        row.submitdate = new Date(latest + 600000).toISOString().slice(0, 19).replace('T', ' ');
        responses.push(row);
      }
      process.stdout.write(`\ruploaded ${counter} recordings`);
    }
    console.log('\n' + demo(['responses'], JSON.stringify(responses)));
    docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'touch', '/recording-state/demo-seeded']);
  } else {
    console.log('Recordings already seeded.');
  }

  // Survey 800003: one audio and one video question, to try both media in the editors.
  const attributeSurvey = JSON.parse(demo(['attributeSurvey']));
  const attributeSeeded = docker(['exec', '-T', 'upload-service', 'sh', '-c', 'test -f /recording-state/demo-seeded-attribute && echo yes || echo no']);
  if (attributeSeeded !== 'yes') {
    const clips = {audio: await recordClips('audio'), video: await recordClips('video')};
    const rows = [];
    for (let respondent = 1; respondent <= 3; respondent++) {
      const row = {submitdate: new Date().toISOString().slice(0, 19).replace('T', ' ')};
      for (const [code, media] of [['VOICE', 'audio'], ['CAMERA', 'video']]) {
        row[code] = await upload(attributeSurvey.sid, attributeSurvey.questions[code].qid, code, clips[media][respondent], media);
      }
      rows.push(row);
    }
    console.log(demo(['responses', `--sid=${attributeSurvey.sid}`], JSON.stringify(rows)));
    docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'touch', '/recording-state/demo-seeded-attribute']);
  }
  console.log(`Survey for the editors ${attributeSurvey.sid}: ${BASE}/index.php/editorLink/index?route=survey%2F${attributeSurvey.sid}`);

  // Quality presets (800004): one question per preset, one recording each.
  const presetsSurvey = JSON.parse(demo(['attributeSurvey', '--sid=800004']));
  const presetsSeeded = docker(['exec', '-T', 'upload-service', 'sh', '-c', 'test -f /recording-state/demo-seeded-presets && echo yes || echo no']);
  if (presetsSeeded !== 'yes') {
    const clips = {audio: await recordClips('audio'), video: await recordClips('video')};
    const captures = {
      AUDIOSTD: {preset: 'standard', sampleRate: 48000, channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true},
      AUDIOHIGH: {preset: 'high', sampleRate: 48000, channelCount: 1, echoCancellation: false, noiseSuppression: false, autoGainControl: false},
      VIDEOSTD: {preset: 'standard', width: 640, height: 360, frameRate: 24},
      VIDEOHIGH: {preset: 'high', width: 1280, height: 720, frameRate: 30},
    };
    const row = {submitdate: new Date().toISOString().slice(0, 19).replace('T', ' ')};
    for (const code of Object.keys(captures)) {
      const media = code.startsWith('VIDEO') ? 'video' : 'audio';
      row[code] = await upload(presetsSurvey.sid, presetsSurvey.questions[code].qid, code, clips[media][2], media, captures[code]);
    }
    console.log(demo(['responses', `--sid=${presetsSurvey.sid}`], JSON.stringify([row])));
    docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'touch', '/recording-state/demo-seeded-presets']);
  }
  console.log(`Quality presets survey ${presetsSurvey.sid}: ${BASE}/index.php/${presetsSurvey.sid}?newtest=Y`);

  // "Recording demo" (800005): question types Audio/Video recording and Short text + Record the answer.
  const typesSurvey = JSON.parse(demo(['typesSurvey']));
  const typesSeeded = docker(['exec', '-T', 'upload-service', 'sh', '-c', 'test -f /recording-state/demo-seeded-types && echo yes || echo no']);
  if (typesSeeded !== 'yes') {
    const clips = {audio: await recordClips('audio'), video: await recordClips('video')};
    const rows = [];
    for (let respondent = 1; respondent <= 3; respondent++) {
      const row = {submitdate: new Date(Date.now() - respondent * 3600000).toISOString().slice(0, 19).replace('T', ' ')};
      for (const [code, media] of [['TYPEAUDIO', 'audio'], ['TYPEVIDEO', 'video'], ['SHORTVIDEO', 'video']]) {
        row[code] = await upload(typesSurvey.sid, typesSurvey.questions[code].qid, code, clips[media][respondent], media);
      }
      rows.push(row);
    }
    console.log(demo(['responses', `--sid=${typesSurvey.sid}`], JSON.stringify(rows)));
    docker(['exec', '-T', '-u', 'www-data', 'upload-service', 'touch', '/recording-state/demo-seeded-types']);
  }
  console.log(`Recording demo ${typesSurvey.sid}: ${BASE}/index.php/${typesSurvey.sid}?newtest=Y`);

  const recordingsPage = `${BASE}/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=${survey.sid}`;
  console.log(`\nRecordings page: ${recordingsPage}`);
  console.log(`Logins: admin / ${PASSWORDS.admin}, reader / ${PASSWORDS.reader} (responses read, German), outsider / ${PASSWORDS.outsider} (no permission)`);
  if (!process.argv.includes('--no-open') && process.platform === 'win32') {
    // rundll32 avoids cmd.exe, which would split the URL at every &.
    spawn('rundll32', ['url.dll,FileProtocolHandler', recordingsPage], {detached: true, stdio: 'ignore'}).unref();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
