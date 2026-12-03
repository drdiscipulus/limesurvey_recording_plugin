// SPDX-License-Identifier: GPL-3.0-only

// The respondent's path on the live stack (run by scripts/test-integration.ps1
// in three modes): "admin" logs in, "baseline" submits a survey without
// recording questions, "recording" records audio and video, checks that a
// forged answer is rejected and that saved answers survive navigation.
// Console warnings and failed requests are kept as evidence.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { base, adminPassword, BASELINE_SURVEY, RECORDING_SURVEY } = require('./support.cjs');

const mode = process.argv[2] || 'baseline';

(async () => {
  const browser = await chromium.launch({args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream']});
  const context = await browser.newContext({permissions: ['microphone', 'camera']});
  const page = await context.newPage();
  const errors = [];
  const consoleMessages = [];
  page.on('console', message => {
    if (['warning', 'error'].includes(message.type())) consoleMessages.push({type: message.type(), text: message.text(), location: message.location()});
  });
  page.on('pageerror', error => errors.push(error.message));
  page.on('response', response => { if (response.status() >= 400) errors.push(`${response.status()} ${response.url()}`); });
  try {
    if (mode === 'admin') {
      await page.goto(`${base}/index.php/admin`);
      await page.locator('#user').fill('admin');
      await page.locator('#password').fill(adminPassword);
      await page.locator('[name=login_submit]').click();
      await page.waitForLoadState('networkidle');
      assert.equal(await page.locator('#user').count(), 0);
      console.log('Admin login passed');
    } else if (mode === 'recording') {
      await page.goto(`${base}/index.php/${RECORDING_SURVEY}?newtest=Y&lang=en`);
      await page.locator('input[type=text]').first().fill('local-recording-respondent');
      await page.locator('#ls-button-submit').click();
      await page.waitForLoadState('networkidle');
      for (let i = 0; i < 2; i++) {
        await page.locator('[data-mrq-action=start]').click();
        await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'countdown');
        await expect(page.locator('[data-mrq-timer]')).toBeHidden();
        await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'recording');
        await page.waitForTimeout(1300);
        const uploaded = page.waitForResponse(r => r.url().includes('/api/v1/recordings') && r.request().method() === 'POST');
        await page.locator('[data-mrq-action=stop]').click();
        await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'stopped');
        await expect(page.locator('[data-mrq-answer-field]')).toHaveValue('');
        const media = page.locator(i === 0 ? '[data-mrq-audio-preview]' : '[data-mrq-video-recorded]');
        await expect(media).toHaveAttribute('preload', 'none');
        for (let replay = 0; replay < 2; replay++) {
          await page.locator('[data-mrq-action=play-preview]').click();
          await expect.poll(() => media.evaluate(node => node.ended)).toBe(true);
          assert.equal(await media.evaluate(node => node.error), null);
          await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'stopped');
        }
        await page.locator('[data-mrq-action=upload]').click();
        const response = await uploaded;
        console.log('Upload', response.status(), await response.text());
        assert.equal(response.status(), 201);
        // Stored under its reference only: no respondent data in the file name.
        assert.match((await response.json()).file_name, /^[A-Za-z0-9_-]{22}[.](webm|m4a|mp4)$/);
        await page.waitForFunction(() => document.querySelector('[data-mrq-answer-field]')?.value.startsWith('rec_s1_'));
        const reference = await page.locator('[data-mrq-answer-field]').inputValue();
        if (i === 0) {
          const field = await page.locator('[data-mrq-answer-field]').getAttribute('name');
          await page.route(`**/index.php/${RECORDING_SURVEY}`, async route => {
            const request = route.request();
            if (request.method() === 'POST') {
              const data = new URLSearchParams(request.postData());
              data.set(field, 'rec_forged_reference');
              await route.continue({postData: data.toString()});
            } else { await route.continue(); }
          }, {times: 1});
          await page.locator('#ls-button-submit').click();
          await page.waitForLoadState('networkidle');
          assert.match(await page.locator('body').innerText(), /Audio recording question/);
          assert.notEqual(await page.locator('[data-mrq-answer-field]').inputValue(), 'rec_forged_reference');
          await page.locator('#bootstrap-alert-box-modal [data-bs-dismiss="modal"]').last().click();
          await page.locator('[data-mrq-answer-field]').evaluate((node, value) => {node.value = value; node.dispatchEvent(new Event('change', {bubbles: true}));}, reference);
          console.log('Forged native POST reference rejected');
        }
        await page.locator('#ls-button-submit').click();
        await page.waitForLoadState('networkidle');
        await page.locator('#ls-button-previous').click();
        await page.waitForLoadState('networkidle');
        assert.equal(await page.locator('[data-mrq-answer-field]').inputValue(), reference);
        await page.reload();
        await page.waitForLoadState('networkidle');
        assert.equal(await page.locator('[data-mrq-answer-field]').inputValue(), reference);
        const refreshNotice = page.locator('#bootstrap-alert-box-modal.show [data-bs-dismiss="modal"]').last();
        if (await refreshNotice.isVisible()) { await refreshNotice.click(); }
        await page.locator('#ls-button-submit').click();
        await page.waitForLoadState('networkidle');
        console.log('Saved reference survives previous/next and refresh');
      }
      await page.locator('input[type=text]').first().fill('finished');
      await page.locator('#ls-button-submit').click();
      await page.waitForLoadState('networkidle');
      assert.match(await page.locator('body').innerText(), /saved|completed|Thank you/i);
    } else {
      await page.goto(`${base}/index.php/${BASELINE_SURVEY}?newtest=Y&lang=en`);
      console.log((await page.locator('body').innerText()).slice(-4000));
      await page.locator('input[type=text]').first().fill('LS7 normal baseline response');
      await page.locator('#ls-button-submit').click();
      await page.waitForLoadState('networkidle');
      assert.match(await page.locator('body').innerText(), /saved|completed|Thank you/i);
      console.log('Normal survey submission passed');
    }
    if (mode === 'admin') {
      // Stock LimeSurvey 7 dashboard defects, reproduced without any custom
      // plugin; recorded as evidence but not attributed to this plugin.
      const known = errors.filter(error => error === `403 ${base}/application/extensions/admin/BoxesWidget/assets/boxes-widget.js`
        || new RegExp(`^404 ${base}/tmp/assets/[a-f0-9]+/script\\.js$`).test(error));
      fs.mkdirSync('test-results/evidence', {recursive: true});
      fs.writeFileSync('test-results/evidence/baseline-dashboard-errors.json', JSON.stringify(known, null, 2));
      if (known.length) console.log('BASELINE STOCK-IMAGE DEFECTS', JSON.stringify(known));
      assert.deepEqual(errors.filter(error => !known.includes(error)), []);
    } else {
      assert.deepEqual(errors, []);
      assert.deepEqual(consoleMessages.filter(message => message.type === 'error' || /\[MediaRecordingQuestion\]/.test(message.text)), []);
    }
    await page.screenshot({path: `test-results/recording-walk-${mode}.png`, fullPage: true});
  } catch (error) {
    console.error('URL', page.url(), '\n', (await page.locator('body').innerText()).slice(-7000));
    fs.writeFileSync(`test-results/recording-walk-${mode}-failure.html`, await page.content());
    throw error;
  } finally {
    fs.mkdirSync('test-results/evidence', {recursive: true});
    fs.writeFileSync(`test-results/evidence/console-${new URL(base).port}-${mode}.json`, JSON.stringify(consoleMessages, null, 2));
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
