// SPDX-License-Identifier: GPL-3.0-only

'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

// Real Chrome MediaRecorder output: the service checks and remuxes every upload with ffmpeg.
const MEDIA = path.join(__dirname, '..', 'fixtures', 'media');
const media = name => fs.readFileSync(path.join(MEDIA, name));
const AUDIO = media('audio.webm');

const API_URL = (process.env.MRQ_API_URL || 'http://127.0.0.1:18081').replace(/\/$/, '');
const SIGNING_SECRET = (process.env.MRQ_TEST_SIGNING_SECRET || '').trim();
const ALLOWED_ORIGIN = (process.env.MRQ_TEST_ALLOWED_ORIGIN || 'http://survey.test').replace(/\/$/, '');
const AUDIO_MAX_BYTES = parsePositiveInteger(
  process.env.MRQ_TEST_AUDIO_MAX_BYTES,
  7048576 // derived Audio High ceiling for the default 300 s cap; uploads above it always fail
);
const RUN_ID = `${Date.now().toString(36)}-${crypto.randomBytes(5).toString('hex')}`;

if (SIGNING_SECRET.length < 32) {
  throw new Error(
    'MRQ_TEST_SIGNING_SECRET must match the service signing secret and contain at least 32 bytes.'
  );
}

function parsePositiveInteger(value, fallback) {
  if (value === undefined || value === '') {
    return fallback;
  }

  const parsed = Number.parseInt(value, 10);
  if (!Number.isSafeInteger(parsed) || parsed < 1) {
    throw new Error('MRQ_TEST_AUDIO_MAX_BYTES must be a positive integer.');
  }

  return parsed;
}

function base64Url(value) {
  return Buffer.from(value)
    .toString('base64')
    .replace(/=/g, '')
    .replace(/\+/g, '-')
    .replace(/\//g, '_');
}

function createGrant(overrides = {}) {
  const now = Math.floor(Date.now() / 1000);
  const claims = {
    ver: 2,
    iss: 'MediaRecordingQuestion',
    iat: now - 1,
    exp: now + 600,
    jti: `api-test-${RUN_ID}-${crypto.randomBytes(4).toString('hex')}`,
    sid: '910001',
    qid: '420001',
    qcode: 'AUDIO1',
    med: 'audio',
    sub: base64Url(crypto.randomBytes(32)),
    ...overrides,
  };
  const header = {alg: 'HS256', typ: 'MRQ'};
  const unsigned = `${base64Url(JSON.stringify(header))}.${base64Url(JSON.stringify(claims))}`;
  const signature = crypto.createHmac('sha256', SIGNING_SECRET).update(unsigned).digest();

  return `${unsigned}.${base64Url(signature)}`;
}

function minimalWebm(extraBytes = 60) {
  const bytes = Buffer.alloc(4 + extraBytes);
  bytes.set([0x1a, 0x45, 0xdf, 0xa3], 0);
  return bytes;
}

function uploadForm({bytes = AUDIO, durationMs = 1250, previousReference = ''} = {}) {
  const form = new FormData();
  form.append('file', new Blob([bytes], {type: 'audio/webm'}), 'recording.webm');
  form.append('duration_ms', String(durationMs));
  if (previousReference !== '') {
    form.append('previous_file_reference', previousReference);
  }

  return form;
}

async function request(path, options = {}) {
  let response;
  try {
    response = await fetch(`${API_URL}${path}`, options);
  } catch (error) {
    throw new Error(`Could not reach ${API_URL}: ${error.message}`);
  }

  const rawBody = await response.text();
  let body = null;
  if (rawBody !== '') {
    try {
      body = JSON.parse(rawBody);
    } catch (error) {
      throw new Error(
        `${options.method || 'GET'} ${path} returned non-JSON body (${response.status}): ${rawBody.slice(0, 200)}`
      );
    }
  }

  return {response, body};
}

async function upload({
  grant,
  idempotencyKey,
  bytes,
  durationMs,
  previousReference,
  includeAuthorization = true,
} = {}) {
  const headers = {
    Origin: ALLOWED_ORIGIN,
    'Idempotency-Key': idempotencyKey || `upload-${RUN_ID}-${crypto.randomBytes(4).toString('hex')}`,
  };
  if (includeAuthorization) {
    headers.Authorization = `Bearer ${grant}`;
  }

  return request('/api/v1/recordings', {
    method: 'POST',
    headers,
    body: uploadForm({bytes, durationMs, previousReference}),
  });
}

function assertError(result, status, errorCode) {
  assert.equal(result.response.status, status, JSON.stringify(result.body));
  assert.equal(result.body?.success, false);
  assert.equal(result.body?.error_code, errorCode);
  assert.equal(typeof result.body?.message, 'string');
  assert.ok(result.body.message.length > 0);
}

function assertUploadSuccess(result) {
  assert.equal(result.response.status, 201, JSON.stringify(result.body));
  assert.equal(result.body?.success, true);
  assert.match(result.body.file_reference, /^rec_s1_[A-Za-z0-9_-]{22}_[A-Za-z0-9_-]{43}$/);
  assert.equal(typeof result.body.file_name, 'string');
  assert.ok(result.body.file_name.length > 0);
  assert.equal(result.body.mime_type, 'audio/webm');
  assert.equal(typeof result.body.file_size, 'number');
  assert.ok(result.body.file_size > 0);
  assert.ok(!Number.isNaN(Date.parse(result.body.created_at)));
}

test('health and the configured exact CORS origin are ready', async () => {
  const health = await request('/health', {
    headers: {Origin: ALLOWED_ORIGIN},
  });
  assert.equal(health.response.status, 200, JSON.stringify(health.body));
  assert.deepEqual({success: health.body.success, status: health.body.status, problems: health.body.problems}, {success: true, status: 'ready', problems: []});
  assert.ok(health.body.limits.audio_max_bytes > 0 && health.body.limits.video_max_bytes > 0, 'limits are published');
  assert.deepEqual(health.body.warnings, [], 'PHP accepts every preset ceiling');
  assert.equal(health.response.headers.get('access-control-allow-origin'), ALLOWED_ORIGIN);

  const preflight = await request('/api/v1/recordings', {
    method: 'OPTIONS',
    headers: {
      Origin: ALLOWED_ORIGIN,
      'Access-Control-Request-Method': 'POST',
      'Access-Control-Request-Headers': 'authorization,idempotency-key,content-type',
    },
  });
  assert.equal(preflight.response.status, 204);
  assert.equal(preflight.body, null);
  assert.equal(preflight.response.headers.get('access-control-allow-origin'), ALLOWED_ORIGIN);
  assert.match(preflight.response.headers.get('access-control-allow-methods') || '', /POST/);
  assert.match(preflight.response.headers.get('access-control-allow-headers') || '', /Authorization/i);
});

test('an unlisted browser origin is rejected before routing or authentication', async () => {
  const result = await request('/health', {
    headers: {Origin: 'https://attacker.invalid'},
  });
  assertError(result, 403, 'ORIGIN_NOT_ALLOWED');
  assert.equal(result.response.headers.get('access-control-allow-origin'), null);
});

test('a recording upload without a bearer grant is rejected', async () => {
  const result = await upload({
    idempotencyKey: `missing-auth-${RUN_ID}`,
    includeAuthorization: false,
  });
  assertError(result, 401, 'UNAUTHORIZED');
});

test('valid WebM upload, idempotency, and a same-page replacement chain', async () => {
  const subject = base64Url(crypto.randomBytes(32));
  const grant = createGrant({sub: subject});
  const bytes = AUDIO;
  const firstKey = `initial-${RUN_ID}`;

  const first = await upload({grant, idempotencyKey: firstKey, bytes, durationMs: 1250});
  assertUploadSuccess(first);
  assert.equal(first.response.headers.get('access-control-allow-origin'), ALLOWED_ORIGIN);

  const replay = await upload({grant, idempotencyKey: firstKey, bytes, durationMs: 1250});
  assertUploadSuccess(replay);
  assert.deepEqual(replay.body, first.body);

  const conflict = await upload({grant, idempotencyKey: firstKey, bytes, durationMs: 1251});
  assertError(conflict, 409, 'IDEMPOTENCY_CONFLICT');

  const second = await upload({
    grant,
    idempotencyKey: `replacement-1-${RUN_ID}`,
    bytes,
    durationMs: 1500,
    previousReference: first.body.file_reference,
  });
  assertUploadSuccess(second);
  assert.equal(second.body.replaces_file_reference, first.body.file_reference);
  assert.notEqual(second.body.file_reference, first.body.file_reference);

  const third = await upload({
    grant,
    idempotencyKey: `replacement-2-${RUN_ID}`,
    bytes,
    durationMs: 1750,
    previousReference: second.body.file_reference,
  });
  assertUploadSuccess(third);
  assert.equal(third.body.replaces_file_reference, second.body.file_reference);
  assert.notEqual(third.body.file_reference, second.body.file_reference);

  const foreignUnclaimedGrant = createGrant({
    sub: base64Url(crypto.randomBytes(32)),
  });
  const crossSubject = await upload({
    grant: foreignUnclaimedGrant,
    idempotencyKey: `cross-subject-${RUN_ID}`,
    bytes,
    durationMs: 2000,
    previousReference: third.body.file_reference,
  });
  assertError(crossSubject, 409, 'REPLACEMENT_CONFLICT');

  const resumedSessionGrant = createGrant({
    sub: base64Url(crypto.randomBytes(32)),
    previous_ref: first.body.file_reference,
  });
  const resumedReplacement = await upload({
    grant: resumedSessionGrant,
    idempotencyKey: `resumed-replacement-${RUN_ID}`,
    bytes,
    durationMs: 2100,
    previousReference: first.body.file_reference,
  });
  assertUploadSuccess(resumedReplacement);
  assert.equal(resumedReplacement.body.replaces_file_reference, first.body.file_reference);
});

test('a declared WebM file with an invalid container signature is rejected', async () => {
  const result = await upload({
    grant: createGrant(),
    idempotencyKey: `malformed-${RUN_ID}`,
    bytes: Buffer.from('not an EBML/WebM container'),
  });
  assertError(result, 422, 'INVALID_MEDIA');
});

test('ffmpeg refuses unreadable media and stores a remux without metadata and with the real duration', async () => {
  const corrupt = await upload({grant: createGrant(), idempotencyKey: `corrupt-${RUN_ID}`, bytes: media('corrupt.webm')});
  assertError(corrupt, 422, 'INVALID_MEDIA');
  const video = await upload({grant: createGrant(), idempotencyKey: `video-in-audio-${RUN_ID}`, bytes: media('video.webm')});
  assertUploadSuccess(video); // an audio grant keeps the sound track only

  const sid = '910003';
  const stored = await upload({grant: createGrant({sid}), bytes: media('audio-with-metadata.webm'), durationMs: 9999});
  assertUploadSuccess(stored);
  const list = await adminJson(`/api/v1/admin/surveys/${sid}/recordings`, createAdminGrant({sid}));
  const item = list.body.recordings.find(recording => recording.file_reference === stored.body.file_reference);
  assert.equal(item.duration_ms, 3960, 'the duration comes from the file, not from the browser');
  const download = await admin(`/api/v1/admin/surveys/${sid}/recordings/${item.file_reference}/media`, createAdminGrant({sid, act: 'download', ref: item.file_reference}));
  const bytes = Buffer.from(await download.arrayBuffer());
  const zip = Buffer.from(await (await adminArchive(`/api/v1/admin/surveys/${sid}/recordings.zip`, createAdminGrant({sid, act: 'download'}))).arrayBuffer());
  assert.ok(zip.includes(Buffer.from(crypto.createHash('sha256').update(bytes).digest('hex'))), 'recordings.csv lists the hash of the stored file');
  assert.ok(!bytes.includes(Buffer.from('Participant P123')) && !bytes.includes(Buffer.from('Jane Doe')), 'metadata is removed');
});

test('audio larger than the configured application limit is rejected', async () => {
  const bytes = minimalWebm(AUDIO_MAX_BYTES - 3);
  assert.equal(bytes.length, AUDIO_MAX_BYTES + 1);

  const result = await upload({
    grant: createGrant(),
    idempotencyKey: `oversize-${RUN_ID}`,
    bytes,
  });
  assertError(result, 413, 'FILE_TOO_LARGE');
});

test('the removed recording GET and DELETE routes return 404', async () => {
  const grant = createGrant();
  for (const method of ['GET', 'DELETE']) {
    const result = await request('/api/v1/recordings', {
      method,
      headers: {
        Origin: ALLOWED_ORIGIN,
        Authorization: `Bearer ${grant}`,
      },
    });
    assertError(result, 404, 'NOT_FOUND');
  }
});

test('saved recordings can only be deleted by their owner and deletion retries are safe', async () => {
  const sub = base64Url(crypto.randomBytes(32));
  const grant = createGrant({sub});
  const idempotencyKey = `delete-${RUN_ID}`;
  const saved = await upload({grant, idempotencyKey});
  assertUploadSuccess(saved);
  const reference = saved.body.file_reference;
  const remove = (token, ref = reference) => request('/api/v1/recordings/delete', {
    method: 'POST', headers: {Origin: ALLOWED_ORIGIN, Authorization: `Bearer ${token}`},
    body: new URLSearchParams({file_reference: ref}),
  });
  assertError(await remove(createGrant()), 403, 'DELETE_FORBIDDEN');
  assertError(await remove(createGrant({sub, qid: '420002'})), 403, 'DELETE_FORBIDDEN');
  assertError(await remove(createGrant({sub, exp: 1})), 401, 'UPLOAD_GRANT_EXPIRED');
  const deleted = await remove(grant);
  assert.equal(deleted.response.status, 200);
  assert.deepEqual(deleted.body, {success: true, file_reference: reference, deleted: true});
  assert.deepEqual((await remove(grant)).body, deleted.body);
  assertError(await upload({grant, idempotencyKey}), 409, 'RECORDING_DELETED');
  // Reloaded native survey state may still sign the just-deleted reference.
  const resumedGrant = createGrant({sub, previous_ref: reference});
  const fresh = await upload({grant: resumedGrant});
  assertUploadSuccess(fresh);
  assert.notEqual(fresh.body.file_reference, reference);
  assert.equal((await remove(resumedGrant, fresh.body.file_reference)).response.status, 200);
});

// ---- Admin routes (Recordings page) ----

function createAdminGrant(overrides = {}, {type = 'MRQ-ADMIN', key} = {}) {
  const now = Math.floor(Date.now() / 1000);
  const claims = {
    iss: 'MediaRecordingQuestion',
    aud: 'mrq-admin',
    ver: 1,
    iat: now - 1,
    exp: now + 60,
    jti: base64Url(crypto.randomBytes(16)),
    sid: '910001',
    act: 'list',
    uid: '1',
    ...overrides,
  };
  const unsigned = `${base64Url(JSON.stringify({alg: 'HS256', typ: type}))}.${base64Url(JSON.stringify(claims))}`;
  const signingKey = key ?? crypto.createHmac('sha256', SIGNING_SECRET).update('MediaRecordingQuestion admin grant v1').digest();
  return `${unsigned}.${base64Url(crypto.createHmac('sha256', signingKey).update(unsigned).digest())}`;
}

function admin(path, grant, {method = 'GET', headers = {}, body} = {}) {
  return fetch(`${API_URL}${path}`, {method, body, headers: {Authorization: `Bearer ${grant}`, ...headers}});
}

// ZIPs are POST requests; fields such as response_ids go into the form body.
function adminArchive(path, grant, fields = {}) {
  return admin(path, grant, {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: new URLSearchParams(fields).toString(),
  });
}

async function adminJson(path, grant, options) {
  const response = await admin(path, grant, options);
  return {response, body: await response.json()};
}

test('admin routes list, stream and zip only the granted survey', async () => {
  const stored = await upload({grant: createGrant({sid: '910001'}), bytes: AUDIO});
  assertUploadSuccess(stored);
  const other = await upload({grant: createGrant({sid: '910002'})});
  assertUploadSuccess(other);
  const reference = stored.body.file_reference;

  const list = await adminJson('/api/v1/admin/surveys/910001/recordings', createAdminGrant());
  assert.equal(list.response.status, 200);
  assert.ok(Number.isInteger(list.body.retention_days) && list.body.retention_days > 0);
  const item = list.body.recordings.find(recording => recording.file_reference === reference);
  assert.ok(item, 'uploaded recording is listed');
  assert.ok(!list.body.recordings.some(recording => recording.file_reference === other.body.file_reference));
  const expectedDue = Date.parse(item.created_at) + list.body.retention_days * 86400 * 1000;
  assert.equal(Date.parse(item.deletion_due_at), Math.floor(expectedDue / 1000) * 1000);
  assert.equal(item.media_path, undefined);

  const mediaResponse = await admin(`/api/v1/admin/surveys/910001/recordings/${reference}/media?response_id=77`, createAdminGrant({act: 'download', ref: reference}));
  assert.equal(mediaResponse.status, 200);
  assert.equal(mediaResponse.headers.get('content-type'), 'audio/webm');
  assert.equal(mediaResponse.headers.get('content-disposition'), 'attachment; filename="77_AUDIO1.webm"', 'named by response ID and question code');
  const bytes = Buffer.from(await mediaResponse.arrayBuffer());

  const zip = await adminArchive('/api/v1/admin/surveys/910001/recordings.zip', createAdminGrant({act: 'download'}), {response_ids: `${reference}:77`});
  assert.equal(zip.status, 200);
  assert.equal(zip.headers.get('content-type'), 'application/zip');
  const archive = Buffer.from(await zip.arrayBuffer());
  assert.equal(archive.readUInt32LE(0), 0x04034b50);
  assert.ok(archive.includes(Buffer.from('recordings.csv')));
  assert.ok(archive.includes(Buffer.from(reference)), 'CSV index names the reference');
  assert.ok(archive.includes(Buffer.from('77_AUDIO1')), 'the entry is named by response ID');
  assert.ok(archive.includes(bytes), 'stored entry carries the media bytes');
  assert.ok(archive.includes(Buffer.from(crypto.createHash('sha256').update(bytes).digest('hex'))), 'recordings.csv lists the hash of the stored file');

  const foreign = await admin(`/api/v1/admin/surveys/910001/recordings/${other.body.file_reference}/media`, createAdminGrant({act: 'download', ref: other.body.file_reference}));
  assert.equal(foreign.status, 404);
});

test('admin grants are rejected for another survey, another action, after expiry and as upload grants', async () => {
  const path = '/api/v1/admin/surveys/910001/recordings';
  const now = Math.floor(Date.now() / 1000);
  for (const [grant, status, code] of [
    [createAdminGrant({sid: '910002'}), 403, 'ADMIN_SCOPE_MISMATCH'],
    [createAdminGrant({act: 'delete'}), 403, 'ADMIN_SCOPE_MISMATCH'],
    [createAdminGrant({iat: now - 400, exp: now - 300}), 401, 'ADMIN_GRANT_EXPIRED'],
    [createAdminGrant({exp: now + 3600}), 401, 'ADMIN_UNAUTHORIZED'],
    [createAdminGrant({}, {type: 'MRQ'}), 401, 'ADMIN_UNAUTHORIZED'],
    [createAdminGrant({}, {key: SIGNING_SECRET}), 401, 'ADMIN_UNAUTHORIZED'],
    [createGrant({sid: '910001'}), 401, 'ADMIN_UNAUTHORIZED'],
  ]) {
    const result = await adminJson(path, grant);
    assertError(result, status, code);
  }
  const browser = await adminJson(path, createAdminGrant(), {headers: {Origin: ALLOWED_ORIGIN}});
  assertError(browser, 403, 'ADMIN_BROWSER_REQUEST_REFUSED');
  for (const header of [{'X-Forwarded-For': '203.0.113.7'}, {Forwarded: 'for=203.0.113.7'}]) {
    const proxied = await adminJson(path, createAdminGrant(), {headers: header});
    assertError(proxied, 403, 'ADMIN_PROXIED_REQUEST_REFUSED');
  }

  // The other direction: an admin grant cannot upload.
  const asUpload = await upload({grant: createAdminGrant({act: 'download'})});
  assertError(asUpload, 401, 'UNAUTHORIZED');
});

test('admin routes refuse path traversal and malformed references', async () => {
  const grant = () => createAdminGrant({act: 'download'});
  for (const path of [
    '/api/v1/admin/surveys/910001/recordings/..%2F..%2Fetc%2Fpasswd/media',
    '/api/v1/admin/surveys/910001/recordings/rec_aaaaaaaa%2F..%2F..%2Fx/media',
    '/api/v1/admin/surveys/910001/recordings/rec_aaaaaaaa..x/media',
    '/api/v1/admin/surveys/910001%2F..%2F910002/recordings',
  ]) {
    const response = await admin(path, grant());
    assert.equal(response.status, 404, path);
  }
  const missing = await admin('/api/v1/admin/surveys/910001/recordings/rec_doesnotexist_x/media', createAdminGrant({act: 'download', ref: 'rec_doesnotexist_x'}));
  assert.equal(missing.status, 404);
  const badFilter = await adminJson('/api/v1/admin/surveys/910001/recordings?question_id=..%2F1', createAdminGrant());
  assertError(badFilter, 400, 'INVALID_QUESTION_FILTER');
});

test('admin deletion removes the media of the granted survey only and is retry-safe', async () => {
  const stored = await upload({grant: createGrant({sid: '910001'})});
  assertUploadSuccess(stored);
  const reference = stored.body.file_reference;
  const wrongSurvey = await adminJson(`/api/v1/admin/surveys/910002/recordings/${reference}/delete`, createAdminGrant({sid: '910002', act: 'delete', ref: reference}), {method: 'POST'});
  assertError(wrongSurvey, 404, 'RECORDING_NOT_FOUND');
  const readOnly = await adminJson(`/api/v1/admin/surveys/910001/recordings/${reference}/delete`, createAdminGrant({act: 'download', ref: reference}), {method: 'POST'});
  assertError(readOnly, 403, 'ADMIN_SCOPE_MISMATCH');

  for (let attempt = 0; attempt < 2; attempt++) {
    const deleted = await adminJson(`/api/v1/admin/surveys/910001/recordings/${reference}/delete`, createAdminGrant({act: 'delete', ref: reference}), {method: 'POST'});
    assert.equal(deleted.response.status, 200);
    assert.equal(deleted.body.deleted, true);
  }
  const media = await admin(`/api/v1/admin/surveys/910001/recordings/${reference}/media`, createAdminGrant({act: 'download', ref: reference}));
  assert.equal(media.status, 404);
  const list = await adminJson('/api/v1/admin/surveys/910001/recordings?per_page=500', createAdminGrant());
  assert.ok(!list.body.recordings.some(recording => recording.file_reference === reference), 'deleted recordings are no longer listed');
});

test('admin list pages newest first and filters by question and search', async () => {
  const survey = String(920000 + crypto.randomInt(9999));
  const references = [];
  for (let index = 0; index < 27; index++) {
    const stored = await upload({grant: createGrant({sid: survey, qid: index % 3 === 0 ? '420002' : '420001'})});
    assertUploadSuccess(stored);
    references.push(stored.body.file_reference);
  }
  const list = query => adminJson(`/api/v1/admin/surveys/${survey}/recordings?${new URLSearchParams(query)}`, createAdminGrant({sid: survey}));

  const first = await list({per_page: '20'});
  assert.equal(first.response.status, 200);
  assert.deepEqual([first.body.total, first.body.page, first.body.per_page, first.body.pages], [27, 1, 20, 2]);
  assert.equal(first.body.recordings.length, 20);
  const times = first.body.recordings.map(recording => Date.parse(recording.created_at));
  assert.deepEqual(times, [...times].sort((a, b) => b - a), 'newest upload first');
  assert.deepEqual(first.body.questions.map(question => question.question_id), ['420001', '420002']);
  assert.equal((await list({per_page: '20', page: '2'})).body.recordings.length, 7);
  assert.equal((await list({})).body.per_page, 20, "LimeSurvey's default page size");
  assert.equal((await list({per_page: '500'})).body.recordings.length, 27);
  assert.equal((await list({question_id: '420002'})).body.total, 9);
  const search = await list({search: references[13].slice(7, 29).toLowerCase()});
  assert.deepEqual(search.body.recordings.map(recording => recording.file_reference), [references[13]], 'search matches part of the reference');
  assertError(await list({per_page: '30'}), 400, 'INVALID_PAGING');
  assertError(await list({page: '0'}), 400, 'INVALID_PAGING');

  const zip = await adminArchive(`/api/v1/admin/surveys/${survey}/recordings.zip?question_id=420001`, createAdminGrant({sid: survey, act: 'download'}));
  const archive = Buffer.from(await zip.arrayBuffer());
  const entries = archive.toString('latin1').split('PK\x01\x02').length - 1;
  assert.equal(entries, 19, 'ZIP has all 18 recordings of the question plus recordings.csv, regardless of paging');
});

test('the service enforces the duration cap and publishes its derived limits', async () => {
  const tooLong = await upload({grant: createGrant({med: 'audio', qp: 'high'}), durationMs: 303001});
  assertError(tooLong, 413, 'RECORDING_TOO_LONG');
  const atCap = await upload({grant: createGrant({med: 'audio', qp: 'high'}), durationMs: 300000});
  assertUploadSuccess(atCap);

  const health = await request('/health');
  assert.equal(health.response.status, 200);
  // Defaults: 300 s cap; Video High 300 s x 2.548 Mbit/s / 8 x 1.25 + 1 MiB.
  assert.ok(health.body.limits.video_max_bytes <= 120486076);
  assert.ok(Array.isArray(health.body.warnings));
});
