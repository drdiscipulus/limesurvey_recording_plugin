// SPDX-License-Identifier: GPL-3.0-only

// Audit after the recording walk (run by scripts/test-integration.ps1): the
// completed response holds signed references, and the stored metadata and
// media hashes match the questions and the respondent.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { docker, fixture, recordingMetadata, RECORDING_SURVEY } = require('./support.cjs');

const evidence = fixture('evidence');
const response = fixture('responses', `--sid=${RECORDING_SURVEY}`).reverse().find(row => row.submitdate);
assert(response, 'Completed recording response exists');
assert.equal(response[evidence.recording_questions.Q0.field], 'local-recording-respondent');
assert.equal(response[evidence.recording_questions.Q3.field], 'finished');
const media = [];
for (const [code, type] of [['Q1', 'audio'], ['Q2', 'video']]) {
  const question = evidence.recording_questions[code];
  const reference = response[question.field];
  assert.match(reference, /^rec_s1_[A-Za-z0-9_-]+$/);
  const metadata = recordingMetadata(reference);
  assert.equal(metadata.file_reference, reference);
  assert.equal(metadata.survey_id, String(RECORDING_SURVEY));
  assert.equal(metadata.question_id, String(question.qid));
  assert.equal(metadata.question_code, code);
  // No readable respondent data leaves LimeSurvey: not in the metadata, not in the path.
  for (const field of ['identity', 'identity_source', 'respondent_id', 'encoded_identity']) {
    assert.equal(metadata[field], undefined, `metadata has no ${field}`);
  }
  assert.match(metadata.media_path, new RegExp(`^${RECORDING_SURVEY}/${question.qid}/[A-Za-z0-9_-]{22}[.](webm|m4a|mp4)$`));
  assert.equal(metadata.media_type, type);
  assert.equal(metadata.status, 'active');
  assert(metadata.file_size > 0);
  assert(!metadata.media_path.split('/').includes('..'));
  const hash = docker(['exec', '-T', 'upload-service', 'sha256sum', `/recordings/${metadata.media_path}`]).split(' ')[0];
  assert.equal(hash, metadata.file_sha256);
  media.push({type, question: question.qid, reference, bytes: metadata.file_size, hash});
}
fs.mkdirSync('test-results/evidence', {recursive: true});
fs.writeFileSync('test-results/evidence/schema-and-recordings.json', JSON.stringify({...evidence, response, media}, null, 2));
console.log(`LS7: completed response, audio/video metadata without identity, neutral paths and media hashes passed`);
