// SPDX-License-Identifier: GPL-3.0-only

// The longest recording of every quality preset, almost as large as its limit
// allows (run by scripts/test-integration.ps1): 3 to 117 MB go through the
// upload, the single download and the ZIP without losing a byte, and one byte
// too many is refused with a clear code.
const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { base, recordingMetadata } = support;
const SID = support.SIZES_SURVEY;
const SECONDS = 300;
const PRESETS = ['audio standard', 'audio high', 'video standard', 'video high'];

const sha256 = bytes => crypto.createHash('sha256').update(bytes).digest('hex');

/** Five minutes of noise as WebM, made by the upload service's own ffmpeg. */
function noise(media, bytes) {
  // Noise has a lower limit per pixel, so small files need small pictures.
  const picture = bytes > 50e6 ? '480x270' : '160x90';
  const bitrate = Math.floor(bytes * 8 / SECONDS / 1000);
  // Ten seconds are encoded and repeated: noise does not compress, so the bitrate is met.
  const encode = media === 'audio'
    ? `-f lavfi -i anoisesrc=d=10:r=48000 -c:a libopus -vbr off -b:a ${bitrate}k`
    : `-f lavfi -i nullsrc=s=${picture}:r=15:d=10,geq='random(1)*255:128:128' -c:v libvpx -deadline realtime -cpu-used 8 -b:v ${bitrate}k -minrate ${bitrate}k -maxrate ${bitrate}k -bufsize ${bitrate}k`;
  const command = `ffmpeg -v error -y ${encode} /tmp/noise.webm && ffmpeg -v error -stream_loop 29 -i /tmp/noise.webm -t ${SECONDS} -c copy -f webm -; rm /tmp/noise.webm`;
  const args = JSON.parse(process.env.MRQ_TEST_COMPOSE_ARGS);
  return execFileSync('docker', [...args, 'exec', '-T', 'upload-service', 'sh', '-c', command], {maxBuffer: 2 ** 28});
}

(async () => {
  const respondent = await new Respondent(SID).open();
  const stored = [];
  for (const preset of PRESETS) {
    const [recorder] = respondent.recorders();
    const limit = recorder.maxBytes;
    assert.ok(limit > 1e6, `the page names the limit (${limit})`);
    const bytes = noise(recorder.media, limit * 0.93);
    assert.ok(bytes.length < limit && bytes.length > limit * 0.75, `${preset}: ${bytes.length} of ${limit} bytes`);
    const type = `${recorder.media}/webm`;

    const refused = await respondent.upload(recorder, {file: {bytes: Buffer.concat([bytes, Buffer.alloc(limit + 1 - bytes.length)]), type, durationMs: SECONDS * 1000}});
    assert.equal(refused.status, 413, `${preset}: one byte too many: ${JSON.stringify(refused.body)}`);

    const started = Date.now();
    const reference = await respondent.record(recorder, {file: {bytes, type, durationMs: SECONDS * 1000}});
    console.log(`${preset}: ${(bytes.length / 1e6).toFixed(1)} of ${(limit / 1e6).toFixed(1)} MB in ${Date.now() - started} ms`);
    const metadata = recordingMetadata(reference);
    assert.equal(metadata.upload_sha256, sha256(bytes), `${preset}: received unchanged`);
    stored.push({preset, reference, metadata});
    await respondent.send({[recorder.field]: reference});
  }
  assert.ok(respondent.finished(), 'the survey is complete');

  const browser = await chromium.launch();
  try {
    const admin = await support.login(browser);
    const ajax = `${base}/index.php/admin/pluginhelper?sa=ajax&plugin=MediaRecordingQuestion&surveyId=${SID}`;
    for (const {preset, reference, metadata} of stored) {
      const download = await admin.context.request.get(`${ajax}&method=recordingsDownload&reference=${reference}`, {timeout: 120000});
      assert.equal(download.status(), 200, preset);
      const body = await download.body();
      assert.equal(body.length, metadata.file_size, `${preset}: complete`);
      assert.equal(sha256(body), metadata.file_sha256, `${preset}: unchanged`);
    }
    const entries = Object.values(await support.archiveHashes(admin, SID));
    for (const {preset, metadata} of stored) {
      assert.ok(entries.includes(metadata.file_sha256), `${preset}: unchanged in the ZIP`);
    }
  } finally {
    await browser.close();
  }
  console.log('Largest files passed');
})().catch(error => {
  console.error(error);
  process.exit(1);
});
