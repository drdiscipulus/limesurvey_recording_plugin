// SPDX-License-Identifier: GPL-3.0-only

// A survey participant without a browser: loads survey pages, uploads
// recordings with the grants the plugin put into the page and submits the
// answers, over plain HTTP. Hundreds of them can run at the same time, which
// browsers cannot. The recorder itself is tested in recording-walk.cjs and
// tests/browser/.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { base, uploadUrl } = require('./support.cjs');

const MEDIA = path.join(__dirname, '..', 'fixtures', 'media');
const FILES = {
  audio: {bytes: fs.readFileSync(path.join(MEDIA, 'audio.webm')), type: 'audio/webm'},
  video: {bytes: fs.readFileSync(path.join(MEDIA, 'video.webm')), type: 'video/webm'},
};

const decode = text => text.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

/** Attributes of an HTML tag as an object. */
function attributes(tag) {
  const found = {};
  for (const [, name, , double, single] of tag.matchAll(/([a-zA-Z_:][\w:.-]*)\s*=\s*("([^"]*)"|'([^']*)')/g)) {
    found[name.toLowerCase()] = decode(double ?? single ?? '');
  }
  return found;
}

/** The recorder's upload form for one file: {bytes, type, durationMs}. */
function uploadForm(file) {
  const form = new FormData();
  form.append('file', new Blob([file.bytes], {type: file.type}), 'recording.webm');
  form.append('duration_ms', String(file.durationMs || 3960));
  return form;
}

class Respondent {
  /** @param {number} sid @param {{token?: string, lang?: string}} options */
  constructor(sid, {token = '', lang = 'en'} = {}) {
    this.sid = sid;
    this.token = token;
    this.lang = lang;
    this.cookies = new Map();
    this.html = '';
  }

  /** Start the survey (or come back with an access code). */
  async open() {
    return this.load(`${base}/index.php/${this.sid}?newtest=Y&lang=${this.lang}${this.token ? `&token=${this.token}` : ''}`);
  }

  /** Recorders on the current page: question ID and code, media type, answer field, size limit, upload grant. */
  recorders() {
    const grants = new Map([...this.html.matchAll(/MediaRecordingQuestionBootstrap\.push\((\{.*\})\);/g)]
      .map(match => JSON.parse(match[1])).map(config => [String(config.questionId), config]));
    return [...this.html.matchAll(/<[^>]*\bdata-mrq-root\b[^>]*>/g)].map(([tag]) => {
      const config = grants.get(attributes(tag)['data-mrq-question-id']);
      assert.ok(config, `a configuration for ${tag}`);
      return {questionId: Number(config.questionId), media: config.variant.startsWith('video') ? 'video' : 'audio', code: config.questionCode, field: `Q${config.questionId}`, maxBytes: config.constraints.maxFileSizeBytes, grant: config.upload.authToken};
    });
  }

  /** Upload one take, by default a short one; returns the HTTP status and the decoded answer. */
  async upload(recorder, {previous = '', key = crypto.randomUUID(), file = FILES[recorder.media]} = {}) {
    const form = uploadForm(file);
    if (previous) form.append('previous_file_reference', previous);
    const response = await fetch(`${uploadUrl}/api/v1/recordings`, {
      method: 'POST', body: form, headers: {Origin: base, Authorization: `Bearer ${recorder.grant}`, 'Idempotency-Key': key},
    });
    return {status: response.status, body: await response.json()};
  }

  /** Upload one take that must succeed; returns its reference. */
  async record(recorder, options) {
    const {status, body} = await this.upload(recorder, options);
    assert.equal(status, 201, `upload for question ${recorder.questionId}: ${JSON.stringify(body)}`);
    return body.file_reference;
  }

  /** A word for every text question on the current page: answer field => word. */
  words() {
    return Object.fromEntries([...this.html.matchAll(/<input\b[^>]*type="text"[^>]*>/g)]
      .map(([tag]) => attributes(tag).name || '').filter(name => /^Q\d+$/.test(name)).map(name => [name, 'word']));
  }

  /** Send the page's form with these answers. */
  async send(answers, button = {move: 'movenext'}) {
    const form = new URLSearchParams();
    for (const [tag] of this.html.matchAll(/<input\b[^>]*>/g)) {
      const input = attributes(tag);
      if (input.name && ['hidden', 'text'].includes(input.type || 'text')) form.set(input.name, input.value || '');
    }
    for (const [name, value] of Object.entries({...answers, ...button})) form.set(name, value);
    return this.load(`${base}/index.php/${this.sid}`, {method: 'POST', body: form});
  }

  /** The survey's end page is shown (it has no survey form any more). */
  finished() {
    return !/<input[^>]*name="thisstep"/.test(this.html);
  }

  /**
   * Walk the whole survey: text questions get a word, recorders a recording.
   *
   * @returns {Promise<Object<string,string>>} answer field => reference
   */
  async complete() {
    await this.open();
    return this.finish();
  }

  /** Answer the current page and all pages after it like complete(). */
  async finish() {
    const references = {};
    for (let page = 0; !this.finished(); page++) {
      assert.ok(page < 30, `survey ${this.sid} does not end:\n${this.text().slice(-1500)}`);
      const answers = this.words();
      const takes = await Promise.all(this.recorders().map(async recorder => [recorder.field, await this.record(recorder)]));
      for (const [field, reference] of takes) answers[field] = references[field] = reference;
      await this.send(answers);
    }
    return references;
  }

  /** The page's visible text, for error messages. */
  text() {
    return this.html.replace(/<(script|style)\b[\s\S]*?<\/\1>/g, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
  }

  async load(url, options = {}) {
    for (let redirects = 0; redirects < 5; redirects++) {
      const response = await fetch(url, {
        ...options, redirect: 'manual',
        // LimeSurvey's web server closes idle connections, which would fail the next request.
        headers: {Connection: 'close', Cookie: [...this.cookies].map(([name, value]) => `${name}=${value}`).join('; ')},
      });
      for (const cookie of response.headers.getSetCookie()) {
        const [name, value] = cookie.split(';')[0].split(/=(.*)/s);
        this.cookies.set(name, value);
      }
      this.html = await response.text();
      const location = response.headers.get('location');
      if (response.status < 300 || response.status >= 400 || !location) {
        assert.equal(response.status, 200, `${url}: ${this.text().slice(0, 1000)}`);
        return this;
      }
      url = new URL(location, url).href;
      options = {};
    }
    throw new Error('Too many redirects');
  }
}

module.exports = {Respondent, FILES, uploadForm};
