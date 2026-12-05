// SPDX-License-Identifier: GPL-3.0-only

// Recording lifecycle: devices, countdown, recording limits, review and preview.
const path = require("node:path");
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
  uploadBodyText,
} = require("./support/recorder-fixture");

test("audio recording uploads and writes the returned file reference", async ({ page }) => {
  await routeUpload(page, async (request) => {
    expect(request.headers().authorization).toBe("Bearer signed-token");
    expect(request.headers()["idempotency-key"]).toBeTruthy();

    const bodyText = uploadBodyText(request);
    expect(bodyText).toContain('name="duration_ms"');
    expect(bodyText).not.toContain('name="survey_id"');
    expect(bodyText).not.toContain('name="question_id"');
    expect(bodyText).not.toContain('name="question_code"');
    expect(bodyText).not.toContain('name="respondent_id"');
    expect(bodyText).not.toContain('name="response_id"');
    expect(bodyText).not.toContain('name="token"');

    return {
      body: {
        success: true,
        file_reference: "rec_audio_001",
        file_name: "r001_audio_q.webm",
        mime_type: "audio/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page, "audiorecording");
  await page.getByRole("button", { name: "Start" }).click();
  await expect(page.getByRole("button", { name: "Finish" })).toBeVisible();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("rec_audio_001");

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(true);
});

test("manual upload mode shows upload button after recording stops", async ({ page }) => {
  let uploadRequests = 0;

  await routeUpload(page, async () => {
    uploadRequests += 1;

    return {
      body: {
        success: true,
        file_reference: "rec_manual_001",
        file_name: "r001_audio_q.webm",
        mime_type: "audio/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page, "audiorecording");
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();

  await expect(page.locator("[data-mrq-status]")).toHaveText("Ready for review.");
  await expect(page.locator("[data-mrq-action='upload']")).toBeVisible();
  await expect(page.locator("[data-mrq-action='retry-upload']")).toBeHidden();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("");
  expect(uploadRequests).toBe(0);

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(false);
  await expect(page.locator(".mrq__notice")).toHaveText("Please save or discard your recording before continuing.");
  await expect(page.locator("[data-mrq-status]")).toHaveText("Ready for review.");

  await page.locator("[data-mrq-action='upload']").click();
  await expect(page.locator(".mrq__notice")).toBeHidden();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("rec_manual_001");
  expect(uploadRequests).toBe(1);

  await expect(page.locator("[data-mrq-action='upload']")).toBeHidden();
  await page.getByRole("button", { name: "Preview" }).click();
  await expect(page.locator("[data-mrq-action='upload']")).toBeHidden();
});

test("video recording requests camera and microphone before uploading", async ({ page }) => {
  await routeUpload(page, async (request) => {
    const bodyText = uploadBodyText(request);
    expect(bodyText).toContain('name="duration_ms"');
    expect(bodyText).not.toContain('name="media_type"');

    return {
      body: {
        success: true,
        file_reference: "rec_video_001",
        file_name: "r001_video_q.webm",
        mime_type: "video/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page, "videorecording");
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("rec_video_001");

  const requests = await page.evaluate(() => window.__mediaRequests);
  expect(requests).toHaveLength(1);
  expect(requests[0].audio).toBeTruthy();
  expect(requests[0].video).toBeTruthy();
});

test("permission denial returns to a usable required-question state", async ({ page }) => {
  await loadFixture(page, "audiorecording", {
    mediaMocks: { permissionErrorName: "NotAllowedError" },
  });

  await page.getByRole("button", { name: "Start" }).click();

  await expect(page.locator("[data-mrq-status]")).toHaveText("Microphone access was denied.");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("");
  await expect(page.getByRole("button", { name: "Start" })).toBeEnabled();

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(true);
});

test("maximum duration stops for review and uploads only on request", async ({ page }) => {
  let uploadRequests = 0;

  await routeUpload(page, async () => {
    uploadRequests += 1;
    return {
      body: {
        success: true,
        file_reference: "rec_s1_max_duration_signature",
        file_name: "audio.webm",
        mime_type: "audio/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page, "audiorecording", { maxDurationSeconds: 1 });
  await page.getByRole("button", { name: "Start" }).click();
  await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'stopped');
  expect(uploadRequests).toBe(0);
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.", {
    timeout: 5_000,
  });
  expect(uploadRequests).toBe(1);
  expect(await page.evaluate(() => window.__recorderStopCount)).toBe(1);
});

test("oversize recording is blocked before an upload request", async ({ page }) => {
  let uploadRequests = 0;

  await routeUpload(page, async () => {
    uploadRequests += 1;
    return { status: 500, body: { success: false } };
  });

  await loadFixture(page, "audiorecording", {
    maxFileSizeBytes: 1,
    mediaMocks: { mediaPayload: "larger-than-one-byte" },
  });
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();

  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording is too large to save.");
  await expect(page.locator("[data-mrq-action=upload]")).toBeHidden();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("");
  expect(uploadRequests).toBe(0);
});

for (const variant of ['audiorecording', 'videorecording']) {
  test(`${variant}: review uses captured duration and uploads only on request`, async ({ page }) => {
    let uploads = 0;
    await routeUpload(page, async () => { uploads++; return {status: 500, body: {success: false}}; });
    await loadFixture(page, variant);
    await page.getByRole('button', {name:'Start',exact:true}).click();
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'recording');
    await page.evaluate(() => {
      const controller = Object.values(window.MediaRecordingQuestion.controllers)[0];
      controller.accumulatedDurationMs = 5000;
    });
    await page.getByRole('button', {name:'Finish',exact:true}).click();
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state','stopped');
    expect(uploads).toBe(0);
    const media = page.locator(variant === 'audiorecording' ? '[data-mrq-audio-preview]' : '[data-mrq-video-recorded]');
    expect(await media.evaluate(e=>e.controls)).toBe(false);
    const timer = await page.locator('[data-mrq-timer]').textContent();
    await page.getByRole('button', {name:'Preview',exact:true}).click();
    await media.evaluate(e => {
      Object.defineProperty(e, 'duration', {configurable: true, value: Infinity});
      Object.defineProperty(e, 'currentTime', {configurable: true, value: 2});
      e.dispatchEvent(new Event('timeupdate'));
    });
    const progress = await page.locator('.mrq__progress').evaluate(e=>({value:e.value,max:e.max}));
    expect(progress.value).toBe(2);
    expect(progress.max).toBeGreaterThanOrEqual(5);
    expect(await page.locator('[data-mrq-timer]').textContent()).toBe(timer);
    await page.getByRole('button', {name:'Pause',exact:true}).click();
    await expect(page.getByRole('button', {name:'Preview',exact:true})).toBeVisible();
    await page.getByRole('button', {name:'Preview',exact:true}).click();
    await media.evaluate(e=>e.dispatchEvent(new Event('ended')));
    await expect(page.getByRole('button', {name:'Preview',exact:true})).toBeVisible();
    await page.getByRole('button', {name:'Preview',exact:true}).click();
    await page.getByRole('button', {name:'Save',exact:true}).click();
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state','upload_error');
    await expect(page.getByRole('button', {name:'Retry',exact:true})).toBeVisible();
    expect(uploads).toBe(1);
    await page.getByRole('button', {name:'Preview',exact:true}).click();
    await page.getByRole('button', {name:'Retry',exact:true}).click();
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state','upload_error');
    expect(uploads).toBe(2);
    page.once('dialog', dialog=>dialog.accept());
    await page.getByRole('button', {name:'Discard',exact:true}).click();
    await expect(page.getByRole('button', {name:'Start',exact:true})).toBeVisible();
    await expect(page.locator('.mrq__playback')).toBeHidden();
  });
}

for (const variant of ['audiorecording', 'videorecording']) {
  test(`${variant}: waits for devices, counts down and allows cancellation before recording`, async ({page}) => {
    await loadFixture(page, variant, {mediaMocks: {mutedAudio: true, delayFrames: true}});
    await page.clock.install();
    const root = page.locator('[data-mrq-root]');
    await page.getByRole('button', {name: 'Start', exact: true}).click();
    await expect(root).toHaveAttribute('data-mrq-state', 'preparing');
    await page.clock.runFor(500);
    expect(await page.evaluate(() => window.__recorderStartCount)).toBe(0);
    await page.evaluate(() => { window.__tracks[0].muted = false; });
    await page.clock.runFor(100);
    if (variant === 'videorecording') {
      await expect(root).toHaveAttribute('data-mrq-state', 'preparing');
      await page.evaluate(() => { window.__framesReady = true; });
      await page.clock.runFor(100);
    }
    await expect(root).toHaveAttribute('data-mrq-state', 'countdown');
    await expect(page.locator('[data-mrq-status]')).toHaveText('Starting in 3...');
    await expect(page.locator('[data-mrq-timer]')).toBeHidden();
    await page.clock.runFor(1000);
    await expect(page.locator('[data-mrq-status]')).toHaveText('Starting in 2...');
    await page.clock.runFor(1000);
    await expect(page.locator('[data-mrq-status]')).toHaveText('Starting in 1...');
    expect(await page.evaluate(() => window.__recorderStartCount)).toBe(0);
    await page.clock.runFor(1100);
    await expect(root).toHaveAttribute('data-mrq-state', 'recording');
    await expect(page.locator('[data-mrq-timer]')).toHaveText('00:00');
    expect(await page.evaluate(() => window.__recorderStartCount)).toBe(1);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name: 'Discard', exact: true}).click();
    await page.getByRole('button', {name: 'Start', exact: true}).click();
    await page.clock.runFor(100);
    await page.getByRole('button', {name: 'Cancel', exact: true}).click();
    await page.clock.runFor(4000);
    await expect(root).toHaveAttribute('data-mrq-state', 'ready');
    expect(await page.evaluate(() => window.__recorderStartCount)).toBe(1);
    expect(await page.evaluate(() => window.__tracks.every(t => t.readyState === 'ended'))).toBe(true);
  });
}

test('late permission after Cancel releases devices without starting a recorder', async ({page}) => {
  await loadFixture(page, 'videorecording', {mediaMocks: {delayPermission: true}});
  await page.getByRole('button', {name: 'Start', exact: true}).click();
  await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'requesting_permission');
  await page.getByRole('button', {name: 'Cancel', exact: true}).click();
  await page.evaluate(() => window.__grantPermission());
  await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'ready');
  expect(await page.evaluate(() => window.__tracks.every(t => t.readyState === 'ended'))).toBe(true);
  expect(await page.evaluate(() => window.__recorderStartCount)).toBe(0);
});

test('device readiness timeout releases devices and offers Start again', async ({page}) => {
  await loadFixture(page, 'videorecording', {mediaMocks: {delayFrames: true}});
  await page.clock.install();
  await page.getByRole('button', {name: 'Start', exact: true}).click();
  await page.clock.runFor(10100);
  await expect(page.getByRole('button', {name: 'Start', exact: true})).toBeEnabled();
  await expect(page.locator('[data-mrq-status]')).toHaveText('Devices not ready. Try Start again.');
  expect(await page.evaluate(() => window.__recorderStartCount)).toBe(0);
  expect(await page.evaluate(() => window.__tracks.every(t => t.readyState === 'ended'))).toBe(true);
});

for (const variant of ['audiorecording', 'videorecording']) {
  test(`${variant}: preview errors preserve the recording and restore review, retry or saved controls`, async ({page}) => {
    await loadFixture(page, variant);
    for (const terminal of ['stopped', 'upload_error', 'upload_success']) {
      await page.evaluate((state) => {
        const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
        c.activeMimeType = c.config.variant === 'videorecording' ? 'video/webm' : 'audio/webm';
        c.recordedChunks = [new Blob(['test'], {type:c.activeMimeType})];
        c.accumulatedDurationMs = 5000;
        c.handleRecorderStop();
        if (state === 'upload_success') { c.markUploadSuccess('rec_s1_previous_valid_signature'); }
        if (state === 'upload_error') { c.markUploadError('Upload failed.'); }
      }, terminal);
      await page.getByRole('button', {name:'Preview', exact:true}).click();
      await page.evaluate(() => {
        const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
        c.mode.previewElement(c.elements).dispatchEvent(new Event('error'));
      });
      await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', terminal);
      await expect(page.locator('.mrq__notice')).toContainText('Your recording has been kept.');
      await expect(page.getByRole('button', {name:'Preview', exact:true})).toBeEnabled();
      await expect(page.getByRole('button', {name:terminal === 'upload_success' ? 'Delete' : terminal === 'upload_error' ? 'Retry' : 'Save', exact:true})).toBeEnabled();
      expect(await page.evaluate(() => !!Object.values(window.MediaRecordingQuestion.controllers)[0].recordingBlob)).toBe(true);
      await expect(page.locator('[data-mrq-file-ref]')).toHaveValue(terminal === 'upload_success' ? 'rec_s1_previous_valid_signature' : '');
      await page.evaluate(() => {
        const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
        c.mode.previewElement(c.elements).play = () => Promise.reject(new Error('Playback unavailable'));
      });
      await page.getByRole('button', {name:'Preview', exact:true}).click();
      await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', terminal);
      await expect(page.locator('.mrq__notice')).toContainText('Your recording has been kept.');
      await page.evaluate(() => {
        const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
        c.mode.previewElement(c.elements).play = () => Promise.resolve();
      });
    }
  });

  test(`${variant}: a rejected old play promise cannot cancel a newer preview`, async ({page}) => {
    await loadFixture(page, variant);
    await page.evaluate(() => {
      const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
      c.recordedChunks = [new Blob(['test'], {type:'audio/webm'})];
      c.handleRecorderStop();
      const m = c.mode.previewElement(c.elements);
      m.play = () => new Promise((resolve, reject) => { window.__rejectOldPlay = reject; });
    });
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    await page.getByRole('button', {name:'Pause', exact:true}).click();
    await page.evaluate(() => {
      const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
      c.mode.previewElement(c.elements).play = () => Promise.resolve();
    });
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    await page.evaluate(() => window.__rejectOldPlay(new DOMException('Interrupted', 'AbortError')));
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'previewing');
    await expect(page.locator('.mrq__notice')).toBeHidden();
  });

  test(`${variant}: preview reloads ended media but preserves paused position`, async ({page}) => {
    await loadFixture(page, variant);
    await page.evaluate(() => {
      const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
      c.activeMimeType = c.config.variant === 'videorecording' ? 'video/webm' : 'audio/webm';
      c.recordedChunks = [new Blob(['test'], {type:c.activeMimeType})];
      c.accumulatedDurationMs = 5000;
      c.handleRecorderStop();
      const m = c.mode.previewElement(c.elements);
      window.__reloads = 0;
      m.load = () => { window.__reloads++; };
      Object.defineProperty(m, 'error', {configurable:true, value:null});
      Object.defineProperty(m, 'currentTime', {configurable:true, writable:true, value:2});
    });
    const media = page.locator(variant === 'audiorecording' ? '[data-mrq-audio-preview]' : '[data-mrq-video-recorded]');
    await expect(media).toHaveAttribute('preload', 'none');
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    await page.getByRole('button', {name:'Pause', exact:true}).click();
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    expect(await media.evaluate(m => m.currentTime)).toBe(2);
    expect(await page.evaluate(() => window.__reloads)).toBe(0);
    await media.evaluate(m => {
      Object.defineProperty(m, 'ended', {configurable:true, value:true});
      m.dispatchEvent(new Event('ended'));
    });
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    expect(await page.evaluate(() => window.__reloads)).toBe(1);
    expect(await media.evaluate(m => m.currentTime)).toBe(2); // No seek assignment.
  });

  test(`${variant}: real media preview starts, resumes and replays`, async ({page, browserName}) => {
    // Real Chrome recordings from tests/fixtures/media unless MRQ_PREVIEW_FIXTURES names other files.
    const fixtures = process.env.MRQ_PREVIEW_FIXTURES || path.join(__dirname, '..', 'fixtures', 'media');
    test.skip(browserName === 'webkit' && process.platform === 'win32', 'Windows WebKit rejects these WebM files even without the plugin; native Safari media verification is required.');
    const kind = variant === 'audiorecording' ? 'audio' : 'video';
    const mime = `${kind}/webm`;
    const supported = await page.evaluate(({kind,mime}) => document.createElement(kind).canPlayType(mime), {kind,mime});
    test.skip(!supported, 'This platform/browser build has no WebM decoder; use a native Safari device for its media codecs.');
    const bytes = require('node:fs').readFileSync(path.join(fixtures, `${kind}.webm`));
    await loadFixture(page, variant, {realMedia:true});
    await page.evaluate(({base64,mime}) => {
      const c = Object.values(window.MediaRecordingQuestion.controllers)[0];
      c.activeMimeType = mime;
      c.recordedChunks = [new Blob([Uint8Array.from(atob(base64), s=>s.charCodeAt(0))], {type:mime})];
      c.accumulatedDurationMs = 5500;
      c.handleRecorderStop();
      window.__mediaErrors = [];
      c.mode.previewElement(c.elements).addEventListener('error', e => window.__mediaErrors.push(e.target.error.message));
    }, {base64:bytes.toString('base64'),mime});
    const media = page.locator(kind === 'audio' ? '[data-mrq-audio-preview]' : '[data-mrq-video-recorded]');
    await expect(media).toHaveAttribute('preload', 'none');
    await page.waitForTimeout(1000); // Exercise delayed user input after binding the Blob.
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    await expect.poll(() => media.evaluate(m=>m.currentTime)).toBeGreaterThan(0.5);
    await page.getByRole('button', {name:'Pause', exact:true}).click();
    const pausedAt = await media.evaluate(m=>m.currentTime);
    await page.waitForTimeout(250);
    expect(Math.abs(await media.evaluate(m=>m.currentTime) - pausedAt)).toBeLessThan(0.1);
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    await expect.poll(() => media.evaluate(m=>m.ended), {timeout:10000}).toBe(true);
    await page.getByRole('button', {name:'Preview', exact:true}).click();
    await expect.poll(() => media.evaluate(m=>m.currentTime)).toBeLessThan(1);
    await expect.poll(() => media.evaluate(m=>m.ended), {timeout:10000}).toBe(true);
    expect(await page.evaluate(() => window.__mediaErrors)).toEqual([]);
    await expect(page.locator('[data-mrq-root]')).toHaveAttribute('data-mrq-state', 'stopped');
    await expect(page.locator('[data-mrq-file-ref]')).toHaveValue('');
  });
}

test("state changes are announced as mrq:state events without answer data", async ({ page }) => {
  await routeUpload(page, async () => ({
    body: {
      success: true,
      file_reference: "rec_events_001",
      file_name: "r001_audio_q.webm",
      mime_type: "audio/webm",
      file_size: 10,
    },
  }));

  await loadFixture(page, "audiorecording");
  await page.evaluate(() => {
    window.__mrqEvents = [];
    document.addEventListener("mrq:state", (event) => {
      window.__mrqEvents.push(event.detail);
    });
  });
  await page.getByRole("button", { name: "Start" }).click();
  await expect(page.getByRole("button", { name: "Finish" })).toBeVisible();
  await page.waitForTimeout(300);
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");

  const events = await page.evaluate(() => window.__mrqEvents);
  const states = events.map((detail) => detail.state);
  for (const state of ["recording", "stopped", "uploading", "upload_success"]) {
    expect(states).toContain(state);
  }
  expect(states.indexOf("recording")).toBeLessThan(states.indexOf("stopped"));
  const stopped = events.find((detail) => detail.state === "stopped");
  expect(stopped.previousState).toBe("recording");
  expect(stopped.durationMs).toBeGreaterThan(0);
  expect(stopped.questionCode).toBeTruthy();
  expect(stopped.media).toBe("audio");
  for (const detail of events) {
    expect(Object.keys(detail).sort()).toEqual(["durationMs", "media", "previousState", "questionCode", "questionId", "state"]);
    expect(JSON.stringify(detail)).not.toContain("rec_events_001");
  }
});

test("a task marked mrq-prompt stays hidden until the first recording starts", async ({ page }) => {
  await loadFixture(page, "audiorecording");
  await page.evaluate(() => {
    const prompt = document.createElement("div");
    prompt.className = "mrq-prompt";
    prompt.textContent = "Describe the last time a customer paid late.";
    document.querySelector("[data-mrq-root] .mrq__intro").appendChild(prompt);
  });
  const prompt = page.locator(".mrq-prompt");
  await expect(prompt).toBeHidden();

  await page.getByRole("button", { name: "Start" }).click();
  await expect(page.getByRole("button", { name: "Finish" })).toBeVisible();
  await expect(prompt).toBeVisible();

  // Discarding the take does not hide the task again.
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="delete"]').click();
  await expect(prompt).toBeVisible();
});

test("a task marked mrq-prompt is shown at once when a saved answer is restored", async ({ page }) => {
  await loadFixture(page, "audiorecording", { answerValue: "rec_s1_existing_abc" });
  await page.evaluate(() => {
    const prompt = document.createElement("div");
    prompt.className = "mrq-prompt";
    prompt.textContent = "Describe the last time a customer paid late.";
    document.querySelector("[data-mrq-root] .mrq__intro").appendChild(prompt);
  });
  await expect(page.locator(".mrq-prompt")).toBeVisible();
});

test("a take shorter than the minimum duration cannot be saved", async ({ page }) => {
  await loadFixture(page, "audiorecording", { minDurationSeconds: 30 });
  await page.getByRole("button", { name: "Start" }).click();
  await expect(page.getByRole("button", { name: "Finish" })).toBeVisible();
  await page.getByRole("button", { name: "Finish" }).click();

  await expect(page.locator(".mrq__notice--sound")).toContainText("shorter than 30 seconds");
  await expect(page.locator('[data-mrq-action="upload"]')).toBeHidden();
  await expect(page.locator('[data-mrq-action="delete"]')).toBeVisible();
});
