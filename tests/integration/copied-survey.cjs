// SPDX-License-Identifier: GPL-3.0-only

// Researchers rarely start from an empty survey: they copy last year's one or
// import an .lss file (run by scripts/test-integration.ps1). Every recording
// setting arrives in the new survey, for Short text questions and for the
// plugin's own question types, and the new survey records.
const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const support = require('./support.cjs');
const { Respondent } = require('./respondent.cjs');

const { base, fixture } = support;

/** Recording settings per question code, without IDs. */
const settings = sid => Object.fromEntries(Object.entries(fixture('attributes', `--sid=${sid}`)).map(([code, question]) => [code, {
  type: question.type, theme: question.theme,
  attributes: Object.fromEntries(Object.entries(question.attributes).filter(([name, value]) => name.startsWith('mrq_') && value !== '').sort()),
}]));

async function post(admin, url, options) {
  const csrf = decodeURIComponent((await admin.context.cookies()).find(cookie => cookie.name === 'YII_CSRF_TOKEN')?.value || '');
  const [kind, fields] = Object.entries(options)[0];
  const response = await admin.context.request.post(`${base}/index.php/${url}`, {[kind]: {YII_CSRF_TOKEN: csrf, ...fields}});
  assert.equal(response.status(), 200, url);
  return newSurveyId(await response.text());
}

/** LimeSurvey's result page links to the new survey. */
function newSurveyId(html) {
  const link = html.match(/surveyAdministration\/view\/?[^"']*?(?:iSurveyID|surveyid)[=/](\d+)/i);
  assert.ok(link, `a link to the new survey: ${html.replace(/<(script|style)\b[\s\S]*?<\/\1>/g, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').slice(-1500)}`);
  return Number(link[1]);
}

(async () => {
  const variants = fixture('variants');
  const browser = await chromium.launch();
  try {
    const admin = await support.login(browser);
    for (const source of [support.SIZES_SURVEY, variants['question-types'].sid, variants['two-languages'].sid]) {
      const expected = settings(source);
      const copied = await post(admin, 'surveyAdministration/copy', {form: {surveyIdToCopy: String(source), copysurveyid: '', copysurveyname: 'Copy', action: 'copysurvey'}});
      const exported = await admin.context.request.get(`${base}/index.php/admin/export/sa/survey/action/exportstructurexml/surveyid/${source}`);
      const imported = await post(admin, 'surveyAdministration/import', {multipart: {action: 'importsurvey', translinksfields: '1', the_file: {name: 'survey.lss', mimeType: 'application/xml', buffer: await exported.body()}}});

      for (const [way, sid] of Object.entries({copied, imported})) {
        assert.notEqual(sid, source, way);
        assert.deepEqual(settings(sid), expected, `survey ${source} ${way}: the settings arrive`);
        fixture('activate', `--sid=${sid}`);
        const references = await new Respondent(sid).complete();
        assert.equal(Object.keys(references).length, Object.keys(expected).length, `${way}: every question records`);
        const listed = await support.listedRecordings(admin, sid);
        assert.deepEqual(Object.keys(listed).sort(), Object.values(references).sort());
        assert.ok(!Object.values(listed).includes('–'), `${way}: with response IDs`);
      }
      console.log(`Survey ${source} copied and imported`);
    }
  } finally {
    await browser.close();
  }
  console.log('Copied surveys passed');
})().catch(error => {
  console.error(error);
  process.exit(1);
});
