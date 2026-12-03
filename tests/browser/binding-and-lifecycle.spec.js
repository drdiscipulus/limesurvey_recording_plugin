// SPDX-License-Identifier: GPL-3.0-only

// Binding shells to their questions, bootstrap and controller teardown.
const { expect, test } = require("@playwright/test");
const {
  recordingShellMarkup,
  loadFixture,
  routeUpload,
} = require("./support/recorder-fixture");

test("off-page bootstrap cannot steal a question through a partial ID or native-name/code collision", async ({ page }) => {
  const warnings = [];
  page.on("console", message => { if (message.type() === "warning") warnings.push(message.text()); });
  await loadFixture(page);
  const result = await page.evaluate(() => {
    const original = window.MediaRecordingQuestion.controllers["101"];
    const absent = window.MediaRecordingQuestion.bootstrapQuestion({questionId: 10, questionCode: "audio_q", variant: "audiorecording"});
    const field = document.querySelector("[data-mrq-answer-field]");
    field.name = "Q101";
    field.id = "answerQ101";
    const collision = window.MediaRecordingQuestion.bootstrapQuestion({questionId: 999, questionCode: "Q101", variant: "audiorecording"});
    return {absent: absent === null, collision: collision === null, id: original.config.questionId, shells: document.querySelectorAll("[data-mrq-root]").length};
  });
  expect(result).toEqual({absent: true, collision: true, id: 101, shells: 1});
  expect(warnings.filter(message => message.includes("[MediaRecordingQuestion]"))).toEqual([]);
});

test("duplicate bootstrap reuses one controller and one event binding", async ({ page }) => {
  await loadFixture(page);

  const bootstrapResult = await page.evaluate(() => {
    const original = window.MediaRecordingQuestion.controllers["101"];
    const duplicate = window.MediaRecordingQuestion.bootstrapQuestion({
      questionId: 101,
      surveyId: 555,
      questionCode: "audio_q",
      variant: "audiorecording",
      required: true,
      upload: {
        endpoint: "https://upload.test/api/v1/recordings",
        responseSubject: "subject-response-42",
        authToken: "signed-token",
      },
    });

    return {
      sameController: original === duplicate,
      controllerCount: Object.keys(window.MediaRecordingQuestion.controllers).length,
    };
  });

  expect(bootstrapResult).toEqual({ sameController: true, controllerCount: 1 });

  await page.getByRole("button", { name: "Start" }).click();
  expect(await page.evaluate(() => window.__mediaRequests.length)).toBe(1);
});

test("two recording questions keep controllers and answer fields independent", async ({ page }) => {
  let requestCount = 0;

  await routeUpload(page, async () => {
    requestCount += 1;
    const suffix = requestCount === 1 ? "audio" : "video";

    return {
      body: {
        success: true,
        file_reference: `rec_s1_${suffix}_reference_signature`,
        file_name: `${suffix}.webm`,
        mime_type: `${suffix === "audio" ? "audio" : "video"}/webm`,
        file_size: 10,
      },
    };
  });

  await loadFixture(page);
  const videoShell = recordingShellMarkup("videorecording", {
    questionId: 102,
    questionCode: "video_q",
  });

  await page.evaluate((markup) => {
    const form = document.getElementById("survey-form");
    form.querySelector("button[type='submit']").insertAdjacentHTML("beforebegin", markup);
    const audioConfig = window.MediaRecordingQuestion.controllers["101"].config;
    const videoConfig = JSON.parse(JSON.stringify(audioConfig));
    videoConfig.questionId = 102;
    videoConfig.questionCode = "video_q";
    videoConfig.variant = "videorecording";
    window.MediaRecordingQuestion.bootstrapQuestion(videoConfig);
  }, videoShell);

  const audioRoot = page.locator("[data-mrq-question-id='101']");
  const videoRoot = page.locator("[data-mrq-question-id='102']");

  await audioRoot.locator("[data-mrq-action='start']").click();
  await audioRoot.locator("[data-mrq-action='stop']").click();
  await audioRoot.locator("[data-mrq-action='upload']").click();
  await expect(audioRoot.locator("[data-mrq-file-ref]")).toHaveValue(
    "rec_s1_audio_reference_signature"
  );
  await expect(videoRoot.locator("[data-mrq-file-ref]")).toHaveValue("");

  await videoRoot.locator("[data-mrq-action='start']").click();
  await videoRoot.locator("[data-mrq-action='stop']").click();
  await videoRoot.locator("[data-mrq-action='upload']").click();
  await expect(videoRoot.locator("[data-mrq-file-ref]")).toHaveValue(
    "rec_s1_video_reference_signature"
  );

  expect(requestCount).toBe(2);
  expect(await page.evaluate(() => Object.keys(window.MediaRecordingQuestion.controllers).sort())).toEqual([
    "101",
    "102",
  ]);
});

test("LimeSurvey 7 shells without a rendered question ID bind through the native question container", async ({ page }) => {
  // LS7 theme variables may not expose the question ID.
  const shell = recordingShellMarkup("audiorecording", { questionId: "101" })
    .replace('data-mrq-question-id="101"', 'data-mrq-question-id=""');
  await routeUpload(page, async (request) => {
    expect(request.headers().authorization).toBe("Bearer signed-token");
    return { body: { success: true, file_reference: "rec_ls7_bound_01", file_name: "a.webm", mime_type: "audio/webm", file_size: 10 } };
  });
  await loadFixture(page, "audiorecording", { bodyMarkup: `
    <form id="survey-form">
      <div id="question101" class="question-container">${shell}</div>
      <button type="submit">Next</button>
    </form>` });

  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-question-id", "101");
  await page.getByRole("button", { name: "Start", exact: true }).click();
  await page.getByRole("button", { name: "Finish", exact: true }).click();
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("rec_ls7_bound_01");
});

test("a question rendered without its recording theme is left to LimeSurvey", async ({ page }) => {
  const bodyMarkup = `
    <form id="survey-form">
      <div id="question101" class="question-container">
        <input type="text" id="answerQ101" name="Q101" value="" />
      </div>
      <button type="submit">Next</button>
    </form>
  `;

  await loadFixture(page, "audiorecording", { bodyMarkup });

  await expect(page.locator("[data-mrq-root]")).toHaveCount(0);
  await expect(page.locator("#answerQ101")).toBeVisible();
  expect(await page.evaluate(() => Object.keys(window.MediaRecordingQuestion.controllers).length)).toBe(0);

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(true);
});

test('page teardown stops devices and permits clean bootstrap without changing the answer', async ({page}) => {
  await loadFixture(page, 'audiorecording', {answerValue:'rec_s1_previous_valid_signature'});
  await page.clock.install();
  await page.getByRole('button', {name:'Replace', exact:true}).click();
  await page.getByRole('button', {name:'Start', exact:true}).click();
  await page.clock.runFor(3100);
  await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'recording');
  const result = await page.evaluate(() => {
    const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
    window.dispatchEvent(new PageTransitionEvent('pagehide', {persisted:false}));
    return {destroyed:c.destroyed,timer:c.timerHandle,controllers:Object.keys(window.MediaRecordingQuestion.controllers).length,stopped:window.__tracks.every(t=>t.readyState==='ended')};
  });
  expect(result).toEqual({destroyed:true,timer:null,controllers:0,stopped:true});
  await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('rec_s1_previous_valid_signature');
  await page.evaluate(() => window.MediaRecordingQuestion.bootstrapQuestion(window.MediaRecordingQuestionBootstrap[0]));
  await expect(page.locator('.mrq__playback')).toHaveCount(1);
  await expect(page.getByRole('button', {name:'Replace', exact:true})).toBeEnabled();
});

test('back-forward cache cancels preparation and leaves Start usable on return', async ({page}) => {
  await loadFixture(page, 'videorecording', {mediaMocks:{delayPermission:true}});
  await page.getByRole('button', {name:'Start', exact:true}).click();
  await page.evaluate(() => {
    window.dispatchEvent(new PageTransitionEvent('pagehide', {persisted:true}));
    window.__grantPermission();
  });
  await expect(page.getByRole('button', {name:'Start', exact:true})).toBeEnabled();
  expect(await page.evaluate(() => window.__tracks.every(t=>t.readyState==='ended'))).toBe(true);
  expect(await page.evaluate(() => Object.values(window.MediaRecordingQuestion.controllers)[0].destroyed)).toBe(false);
});

test('late upload success cannot change an answer after controller teardown', async ({page}) => {
  await loadFixture(page, 'audiorecording', {answerValue:'rec_s1_previous_valid_signature'});
  await page.evaluate(async () => {
    const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
    c.reRecord();
    c.recordedChunks = [new Blob(['test'], {type:'audio/webm'})];
    c.accumulatedDurationMs = 5000;
    c.handleRecorderStop();
    let resolveUpload;
    c.uploadService.upload = () => new Promise(resolve => { resolveUpload = resolve; });
    const upload = c.uploadRecording();
    c.destroy();
    resolveUpload({file_reference:'rec_s1_late_replacement_signature'});
    await upload;
  });
  await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('rec_s1_previous_valid_signature');
  expect(await page.evaluate(() => Object.keys(window.MediaRecordingQuestion.controllers))).toEqual([]);
});
