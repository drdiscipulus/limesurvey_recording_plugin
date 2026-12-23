// SPDX-License-Identifier: GPL-3.0-only

// The upload route as deployed (run by scripts/test-integration.ps1): a real
// Traefik with the labels of deploy/ubuntu-traefik-limesurvey/ and the read
// timeout docs/admin/installation-docker.md asks for. A lecture hall behind
// one IP address saves at the same time, a slow connection needs more than
// Traefik's default minute, the largest video fits, and the admin routes and
// oversized requests stay outside.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const support = require('./support.cjs');
const { Respondent, FILES, uploadForm } = require('./respondent.cjs');

const { base } = support;
const REPO = path.join(__dirname, '..', '..');
const DEPLOY = path.join(REPO, 'deploy', 'ubuntu-traefik-limesurvey');
const PROXY_PORT = Number(new URL(support.uploadUrl).port) + 1;
const PROXY = `http://localhost:${PROXY_PORT}`;
const HALL = 80; // respondents behind one IP address

/** The labels Compose gives the upload service, with the example's own default values. */
function deployedLabels() {
  const config = execFileSync('docker', ['compose', '--env-file', path.join(DEPLOY, 'limesurvey-stack.env.example'),
    '-f', path.join(DEPLOY, 'docker-compose.media-recording.yaml'), 'config', '--format', 'json'],
  {encoding: 'utf8', env: {...process.env, LIMESURVEY_PUBLIC_HOST: 'localhost'}});
  return JSON.parse(config).services['media-recording-upload'].labels;
}

/** Traefik labels as the nested configuration of its file provider. */
function dynamicConfiguration(labels) {
  const configuration = {};
  for (const [label, value] of Object.entries(labels)) {
    const [, protocol, ...keys] = label.split('.');
    if (protocol !== 'http' || keys.at(-1) === 'tls') continue; // no certificate on localhost
    let node = configuration.http ??= {};
    for (const key of keys.slice(0, -1)) node = node[key] ??= {};
    node[keys.at(-1)] = ['middlewares', 'entrypoints', 'prefixes'].includes(keys.at(-1)) ? value.split(',') : /^\d+$/.test(value) ? Number(value) : value;
  }
  for (const service of Object.values(configuration.http.services)) {
    service.loadbalancer = {servers: [{url: `http://upload-service:${service.loadbalancer.server.port}`}]};
  }
  return configuration;
}

/** docker compose with the test stack plus Traefik. */
function startTraefik() {
  const guide = fs.readFileSync(path.join(REPO, 'docs', 'admin', 'installation-docker.md'), 'utf8');
  const readTimeout = guide.match(/^\s*(--entrypoints\.websecure\.transport\.respondingTimeouts\.readTimeout=\w+)$/m);
  assert.ok(readTimeout, 'the installation guide names the read timeout');
  const directory = path.join(REPO, 'test-results', 'traefik');
  fs.mkdirSync(directory, {recursive: true});
  const labels = deployedLabels();
  // YAML is a superset of JSON.
  fs.writeFileSync(path.join(directory, 'dynamic.yml'), JSON.stringify(dynamicConfiguration(labels), null, 2));
  const composeFile = path.join(directory, 'compose.json');
  fs.writeFileSync(composeFile, JSON.stringify({services: {traefik: {
    image: 'traefik:v3.7',
    command: ['--entrypoints.websecure.address=:80', readTimeout[1], '--providers.file.filename=/dynamic/dynamic.yml'],
    volumes: [`${directory}:/dynamic:ro`],
    ports: [`127.0.0.1:${PROXY_PORT}:80`],
  }}}));
  support.docker(['-f', composeFile, 'up', '-d', '--no-deps', '--force-recreate', 'traefik']);
  return () => support.docker(['-f', composeFile, 'rm', '-sf', 'traefik']);
}

async function waitForProxy() {
  for (let attempt = 0; attempt < 60; attempt++) {
    try {
      if ((await fetch(`${PROXY}/mrq-upload/health`)).ok) return;
    } catch { /* starting */ }
    await new Promise(resolve => setTimeout(resolve, 500));
  }
  throw new Error('Traefik does not reach the upload service.');
}

async function requestOf(recorder, file) {
  const encoded = new Response(uploadForm(file));
  return {
    body: Buffer.from(await encoded.arrayBuffer()),
    headers: {
      'Content-Type': encoded.headers.get('content-type'), Origin: base,
      Authorization: `Bearer ${recorder.grant}`, 'Idempotency-Key': crypto.randomUUID(),
    },
  };
}

/** Send a request body evenly over some seconds, like a slow connection. */
function sendSlowly({body, headers}, seconds) {
  return new Promise((resolve, reject) => {
    const request = http.request(`${PROXY}/mrq-upload/api/v1/recordings`, {method: 'POST', headers: {...headers, 'Content-Length': body.length}}, response => {
      response.resume();
      response.on('end', () => resolve(response.statusCode));
    });
    request.on('error', reject);
    const chunk = Math.ceil(body.length / seconds);
    let offset = 0;
    const timer = setInterval(() => {
      request.write(body.subarray(offset, offset + chunk));
      offset += chunk;
      if (offset >= body.length) {
        clearInterval(timer);
        request.end();
      }
    }, 1000);
    request.on('close', () => clearInterval(timer));
  });
}

(async () => {
  const stopTraefik = startTraefik();
  try {
    await waitForProxy();
    const respondents = await Promise.all(Array.from({length: HALL}, () => new Respondent(support.CROWD_SURVEY).open()));
    const recorders = respondents.map(respondent => respondent.recorders()[0]);

    const statuses = await Promise.all(recorders.map(async recorder => {
      const {body, headers} = await requestOf(recorder, FILES.video);
      return (await fetch(`${PROXY}/mrq-upload/api/v1/recordings`, {method: 'POST', body, headers})).status;
    }));
    assert.deepEqual(statuses.filter(status => status !== 201), [], `${HALL} respondents behind one address save at the same time`);
    console.log(`${HALL} uploads from one address passed`);

    const admin = await fetch(`${PROXY}/mrq-upload/api/v1/admin/surveys/${support.CROWD_SURVEY}/recordings`);
    assert.equal(admin.status, 404, 'the admin routes are not published');
    const oversized = await fetch(`${PROXY}/mrq-upload/api/v1/recordings`, {method: 'POST', body: Buffer.alloc(209715201)});
    assert.equal(oversized.status, 413, 'more than 200 MB end at the proxy');

    const slow = await sendSlowly(await requestOf(recorders[0], FILES.video), 75);
    assert.equal(slow, 201, 'an upload of 75 seconds arrives');
    console.log('Behind Traefik passed');
  } finally {
    stopTraefik();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
