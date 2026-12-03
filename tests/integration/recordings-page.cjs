// SPDX-License-Identifier: GPL-3.0-only

// Recordings page on a real LimeSurvey 7 stack (run by scripts/test-integration.ps1
// after the recording walk): menu entry, list with deletion dates, single and
// ZIP download, LimeSurvey permissions for a reader and an outsider, deletion,
// and no admin grant in pages or logs.
const { chromium, expect } = require('@playwright/test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const support = require('./support.cjs');

const { base, docker, fixture, recordingMetadata, adminPassword } = support;
const SID = support.RECORDING_SURVEY;
// Every admin grant starts with this encoded header; it must never leave the server.
const GRANT_PREFIX = Buffer.from('{"alg":"HS256","typ":"MRQ-ADMIN"}').toString('base64url');

// Downloads are checked, so every context accepts them.
const login = (browser, user, password) => support.login(browser, user, password, {acceptDownloads: true});

// Entry point for everyone who may read responses: a link on the Responses page.
async function responsesLink(page) {
  await page.goto(`${base}/index.php/responses/browse?surveyId=${SID}`);
  await page.waitForLoadState('networkidle');
  const link = page.locator('#mrq-recordings-link');
  return (await link.count()) ? link.getAttribute('href') : null;
}

// Classic survey settings pages also carry it in the Tools menu.
async function toolsMenuLink(page) {
  await page.goto(`${base}/index.php/surveyAdministration/rendersidemenulink?subaction=generalsettings&surveyid=${SID}`);
  await page.waitForLoadState('networkidle');
  const link = page.locator('#mrq-recordings-menu, a[href*="recordingsPage"]');
  return (await link.count()) ? link.first().getAttribute('href') : null;
}

function zipEntries(bytes) {
  // LimeSurvey's image has the zip extension: an independent reader of our stream.
  const script = '$f=tempnam(sys_get_temp_dir(),"z");file_put_contents($f,stream_get_contents(STDIN));$z=new ZipArchive;'
    + 'if($z->open($f,ZipArchive::CHECKCONS)!==true){exit(1);}$o=[];for($i=0;$i<$z->numFiles;$i++){$s=$z->statIndex($i);'
    + '$o[$s["name"]]=["size"=>$s["size"],"sha256"=>hash("sha256",$z->getFromIndex($i))];}echo json_encode(["entries"=>$o,"csv"=>$z->getFromName("recordings.csv")]);';
  return JSON.parse(docker(['exec', '-T', 'limesurvey', 'php', '-r', script], {input: bytes}));
}

(async () => {
  const browser = await chromium.launch();
  const evidence = {};
  try {
    const response = fixture('responses', `--sid=${SID}`).reverse().find(row => row.submitdate);
    const questions = fixture('evidence').recording_questions;
    const metadata = {};
    for (const code of ['Q1', 'Q2']) {
      const reference = response[questions[code].field];
      metadata[code] = recordingMetadata(reference);
    }

    // Administrator: menu entry, list, deletion dates, downloads.
    const admin = await login(browser, 'admin', adminPassword);
    const pageUrl = await responsesLink(admin.page);
    assert.ok(pageUrl, 'Responses page links to Recordings for the administrator');
    assert.equal(await toolsMenuLink(admin.page), pageUrl, 'Tools menu has the same Recordings entry');
    await admin.page.goto(new URL(pageUrl, base).href);
    await expect(admin.page.locator('[data-mrq-recordings-table]')).toBeVisible();
    await expect(admin.page.locator('[data-mrq-retention]')).toHaveText('Recordings are deleted automatically 7 days after upload.');
    // Header like the Responses page: breadcrumb and a way back instead of the survey bar.
    await expect(admin.page.locator('.title-bar-breadcrumb')).toContainText('Recordings');
    await expect(admin.page.locator('[data-mrq-back]')).toBeVisible();
    // The response ID filter in the filter row finds exactly that response's recordings (Enter submits).
    await admin.page.locator('[data-mrq-filter-response]').fill(String(response.id));
    await Promise.all([admin.page.waitForURL(/response=/), admin.page.locator('[data-mrq-filter-response]').press('Enter')]);
    await admin.page.waitForLoadState('networkidle');
    const found = await admin.page.locator('[data-mrq-recording]').evaluateAll(rows => rows.map(row => row.getAttribute('data-mrq-recording')).sort());
    assert.deepEqual(found, [metadata.Q1.file_reference, metadata.Q2.file_reference].sort());
    assert.match(admin.page.url(), new RegExp(`response=${response.id}`), 'the filter is in the URL');
    // Sorting by response ID and a page size keep the filter.
    await admin.page.locator('[data-mrq-sort="response"]').click();
    await admin.page.waitForLoadState('networkidle');
    await Promise.all([admin.page.waitForURL(/per_page=5/), admin.page.locator('[data-mrq-page-size]').selectOption('5')]);
    await admin.page.waitForLoadState('networkidle');
    assert.match(admin.page.url(), /sort=response\.asc/);
    assert.match(admin.page.url(), /per_page=5/);
    assert.match(admin.page.url(), new RegExp(`response=${response.id}`));
    await expect(admin.page.locator('[data-mrq-summary]')).toContainText('of 2 result(s)');
    // Selection: both recordings as one ZIP.
    await admin.page.locator('[data-mrq-select-all]').check();
    await expect(admin.page.locator('[data-mrq-selected-count]')).toContainText('2');
    const [selectionDownload] = await Promise.all([
      admin.page.waitForEvent('download'),
      admin.page.locator('[data-mrq-bulk-download]').click(),
    ]);
    const selectionZip = zipEntries(fs.readFileSync(await selectionDownload.path()));
    assert.equal(Object.keys(selectionZip.entries).filter(name => name !== 'recordings.csv').length, 2, `selection ZIP: ${Object.keys(selectionZip.entries)}`);
    await admin.page.goto(new URL(pageUrl, base).href);
    for (const code of ['Q1', 'Q2']) {
      const row = admin.page.locator(`[data-mrq-recording="${metadata[code].file_reference}"]`);
      await expect(row.locator('td').nth(1)).toHaveText(String(response.id));
      const deletion = row.locator('[data-mrq-deletion]');
      const daysLeft = Number(await deletion.getAttribute('data-mrq-days-left'));
      assert.ok(daysLeft >= 6 && daysLeft <= 7, `days left ${daysLeft}`);
      await expect(deletion).toHaveClass(/mrq-recordings__due--soon/);
      const due = new Date(Date.parse(metadata[code].created_at) + 7 * 86400000).toISOString().slice(0, 10);
      await expect(deletion).toContainText(due);
    }
    const html = await admin.page.content();
    assert.ok(!html.includes(GRANT_PREFIX), 'No admin grant in the page');
    await admin.page.screenshot({path: 'test-results/recordings-page-admin.png', fullPage: true});

    const downloadUrl = await admin.page.locator(`[data-mrq-recording="${metadata.Q1.file_reference}"] [data-mrq-download]`).getAttribute('href');
    assert.ok(!downloadUrl.includes(GRANT_PREFIX) && !/grant|token=/i.test(downloadUrl), 'Download URL carries no grant');
    const single = await admin.context.request.get(new URL(downloadUrl, base).href);
    assert.equal(single.status(), 200);
    assert.equal(single.headers()['content-type'], metadata.Q1.mime_type);
    assert.match(single.headers()['content-disposition'], new RegExp(`^attachment; filename="${response.id}_Q1[.](webm|m4a|mp4)"$`), 'named <response ID>_<question code>');
    assert.equal(crypto.createHash('sha256').update(await single.body()).digest('hex'), metadata.Q1.file_sha256);

    const archiveUrl = await admin.page.locator('[data-mrq-archive]').getAttribute('href');
    const archive = await admin.context.request.get(new URL(archiveUrl, base).href);
    assert.equal(archive.status(), 200);
    assert.equal(archive.headers()['content-type'], 'application/zip');
    const zip = zipEntries(await archive.body());
    for (const code of ['Q1', 'Q2']) {
      // <response ID>_<question code>; a reference suffix appears only when an earlier run left a same-named file.
      const name = Object.keys(zip.entries).find(entry => zip.entries[entry].sha256 === metadata[code].file_sha256);
      assert.match(name || '', new RegExp(`^${response.id}_${code}(_[A-Za-z0-9_-]{22})?[.](webm|m4a|mp4)$`), `ZIP entry for ${code}: ${Object.keys(zip.entries)}`);
    }
    const csv = zip.csv.trim().split('\n');
    assert.ok(csv[0].includes('deletion_due_at') && csv[0].includes('response_id') && !csv[0].includes('identity'), csv[0]);
    assert.ok(csv.some(line => line.includes(metadata.Q1.file_reference) && line.includes(`,${response.id},`)), 'the CSV row carries the response ID');
    evidence.zip = Object.keys(zip.entries);

    // Reader: survey read + responses read, no delete.
    const reader = await login(browser, 'researcher', process.env.RESEARCHER_PASSWORD);
    assert.equal(await responsesLink(reader.page), pageUrl, 'Responses page links to Recordings for the reader');
    await reader.page.goto(new URL(pageUrl, base).href);
    await expect(reader.page.locator('[data-mrq-recordings-table]')).toBeVisible();
    // The reader's admin language is German.
    await expect(reader.page.locator('[data-mrq-retention]')).toHaveText('Aufnahmen werden 7 Tage nach dem Hochladen automatisch gelöscht.');
    await expect(reader.page.locator('[data-mrq-recordings-table] thead')).toContainText('Gelöscht am');
    await expect(reader.page.locator('[data-mrq-summary]')).toContainText('Zeige');
    assert.equal(await reader.page.locator('[data-mrq-delete]').count(), 0, 'Reader sees no delete buttons');
    assert.equal((await reader.context.request.get(new URL(downloadUrl, base).href)).status(), 200, 'Reader can download');
    // A valid CSRF token (Yii keeps it in a cookie), so only the permission check can refuse.
    const csrf = decodeURIComponent((await reader.context.cookies()).find(cookie => cookie.name === 'YII_CSRF_TOKEN')?.value || '');
    assert.ok(csrf, 'reader has a CSRF token');
    const deleteUrl = `${base}/index.php/admin/pluginhelper/sa/ajax/plugin/MediaRecordingQuestion/method/recordingsDelete`;
    const readerDelete = await reader.context.request.post(deleteUrl, {form: {YII_CSRF_TOKEN: csrf, surveyId: String(SID), reference: metadata.Q1.file_reference}, maxRedirects: 0});
    assert.equal(readerDelete.status(), 403, 'Reader cannot delete');

    // Outsider: no permission on the survey.
    const outsider = await login(browser, 'outsider', process.env.RESEARCHER_PASSWORD);
    for (const url of [pageUrl, downloadUrl, archiveUrl]) {
      const result = await outsider.context.request.get(new URL(url, base).href, {maxRedirects: 0});
      assert.equal(result.status(), 403, `outsider ${url} -> ${result.status()}`);
    }
    evidence.outsider = 'page, download and ZIP refused with 403';

    // Administrator deletes the video recording on the page.
    admin.page.once('dialog', dialog => dialog.accept());
    await admin.page.goto(new URL(pageUrl, base).href);
    await admin.page.locator(`[data-mrq-recording="${metadata.Q2.file_reference}"] [data-mrq-actions] [data-bs-toggle=dropdown]`).click();
    await Promise.all([
      admin.page.waitForURL(/method=recordingsPage/),
      admin.page.locator(`[data-mrq-delete][value="${metadata.Q2.file_reference}"]`).click(),
    ]);
    await admin.page.waitForLoadState('networkidle');
    await expect(admin.page.locator('[data-mrq-flash]')).toContainText('The recording was deleted.');
    assert.equal(await admin.page.locator(`[data-mrq-recording="${metadata.Q2.file_reference}"]`).count(), 0, 'Deleted recordings disappear from the list');
    assert.equal(await admin.page.locator(`[data-mrq-recording="${metadata.Q1.file_reference}"]`).count(), 1, 'Only the chosen one is deleted');
    assert.equal(docker(['exec', '-T', 'upload-service', 'sh', '-c', `test -e /recordings/${metadata.Q2.media_path} && echo present || echo gone`]), 'gone');
    assert.equal(recordingMetadata(metadata.Q2.file_reference).status, 'deleted');

    const logs = docker(['logs', 'upload-service']);
    assert.ok(new RegExp(`admin action=list survey=${SID} user=\\d+`).test(logs),'Service logs admin actions with the user ID');
    assert.ok(!logs.includes(GRANT_PREFIX), 'No admin grant in the service log');
    fs.mkdirSync('test-results/evidence', {recursive: true});
    fs.writeFileSync('test-results/evidence/recordings-page.json', JSON.stringify(evidence, null, 2));
    console.log('Recordings page: menu, list, deletion dates, downloads, ZIP, permissions and deletion passed');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
