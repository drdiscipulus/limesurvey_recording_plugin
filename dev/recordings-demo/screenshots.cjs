// SPDX-License-Identifier: GPL-3.0-only

// Screenshots of the Recordings page of the local demo (http://localhost:8180,
// survey 800001 with its 62 seeded recordings), written to docs/images/ (used by the README and the survey author guide).
//   node dev/recordings-demo/screenshots.cjs
const { chromium } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const BASE = 'http://localhost:8180';
const SID = process.env.MRQ_DEMO_SID || '800001';
const out = path.join(__dirname, '..', '..', 'docs', 'images');

(async () => {
  fs.mkdirSync(out, {recursive: true});
  const browser = await chromium.launch();
  const page = await browser.newPage({viewport: {width: 1600, height: 1000}, deviceScaleFactor: 2});
  await page.goto(`${BASE}/index.php/admin/authentication/sa/login`);
  await page.locator('#user').fill('admin');
  await page.locator('#password').fill('demo-admin-pass');
  await page.locator('[name=login_submit]').click();
  await page.waitForLoadState('networkidle');
  const recordings = `${BASE}/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=${SID}`;
  const shot = async (name, url, prepare) => {
    await page.goto(url);
    await page.waitForLoadState('networkidle');
    if (prepare) await prepare();
    await page.screenshot({path: path.join(out, name), fullPage: !name.includes('menu'), clip: name.includes('menu') ? {x: 480, y: 380, width: 1120, height: 400} : undefined});
    console.log(path.join(out, name));
  };
  await shot('recordings-page.png', recordings);
  await shot('recordings-selection.png', recordings, async () => {
    for (const box of (await page.locator('[data-mrq-select]').all()).slice(0, 3)) await box.check();
  });
  await shot('recordings-action-menu.png', recordings, async () => {
    await page.locator('[data-mrq-actions] [data-bs-toggle=dropdown]').first().click();
  });
  await browser.close();
})().catch(error => {
  console.error(error);
  process.exit(1);
});
