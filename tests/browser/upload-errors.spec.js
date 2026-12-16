// SPDX-License-Identifier: GPL-3.0-only

// Upload transport, respondent error guidance and retry rules.
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
} = require("./support/recorder-fixture");

test("failed upload blocks submit until retry succeeds", async ({ page }) => {
  let attempt = 0;

  await routeUpload(page, async () => {
    attempt += 1;

    if (attempt === 1) {
      return {
        status: 500,
        body: {
          success: false,
          message: "Upload failed. The server reported an error.",
        },
      };
    }

    return {
      body: {
        success: true,
        file_reference: "rec_retry_001",
        file_name: "r001_audio_q.webm",
        mime_type: "audio/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page, "audiorecording");
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "upload_error");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("");

  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => page.evaluate(() => window.__submitted)).toBe(false);

  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("rec_retry_001");
});

test("upload errors show respondent guidance, an error code and retry only when useful", async ({ page }) => {
  const cases = [
    { body: { success: false, error_code: "INVALID_MEDIA", message: "The uploaded file does not contain a supported media container." }, status: 422,
      text: "Your recording could not be saved. Please discard it and record again. If this keeps happening, open the survey in a different browser (for example Chrome) or on a different device. (Error code: INVALID_MEDIA)", retry: false },
    { body: { success: false, error_code: "UPLOAD_GRANT_EXPIRED" }, status: 401,
      text: "Your session has expired. Please reload the page and record your answer again. (Error code: UPLOAD_GRANT_EXPIRED)", retry: false },
    { body: { success: false, error_code: "INTERNAL_ERROR" }, status: 500,
      text: "A technical problem occurred on our side. Please wait a few minutes and select Save again. (Error code: INTERNAL_ERROR)", retry: true },
  ];
  for (const testCase of cases) {
    await page.unrouteAll();
    await routeUpload(page, async () => ({ status: testCase.status, body: testCase.body }));
    await loadFixture(page, "audiorecording");
    await page.getByRole("button", { name: "Start", exact: true }).click();
    await page.getByRole("button", { name: "Finish", exact: true }).click();
    await page.getByRole("button", { name: "Save", exact: true }).click();
    await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "upload_error");
    await expect(page.locator("[data-mrq-status]")).toHaveText(testCase.text);
    await expect(page.getByRole("button", { name: "Save", exact: true })).toBeVisible({ visible: testCase.retry });
    await expect(page.getByRole("button", { name: "Discard", exact: true })).toBeVisible();
  }
});

test("network failures and non-JSON proxy errors remain retryable", async ({ page }) => {
  let attempt = 0;
  await page.route("https://upload.test/api/v1/recordings", async (route) => {
    attempt += 1;
    if (attempt === 1) { await route.abort("failed"); return; }
    if (attempt === 2) {
      await route.fulfill({ status: 429, headers: { "access-control-allow-origin": "*" }, contentType: "text/plain", body: "Too Many Requests" });
      return;
    }
    await route.fulfill({ status: 201, headers: { "access-control-allow-origin": "*" }, contentType: "application/json",
      body: JSON.stringify({ success: true, file_reference: "rec_network_retry_01", file_name: "r.webm", mime_type: "audio/webm", file_size: 10 }) });
  });
  await loadFixture(page, "audiorecording");
  await page.getByRole("button", { name: "Start", exact: true }).click();
  await page.getByRole("button", { name: "Finish", exact: true }).click();
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("The connection to the server was interrupted. Please check your internet connection and select Save again. (Error code: NETWORK)");
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Too many attempts in a short time. Please wait a minute and select Save again. (Error code: HTTP 429)");
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue("rec_network_retry_01");
});

test("German respondents see translated upload guidance", async ({ page }) => {
  await routeUpload(page, async () => ({ status: 422, body: { success: false, error_code: "INVALID_MEDIA" } }));
  await loadFixture(page, "audiorecording");
  await page.evaluate(() => Object.values(window.MediaRecordingQuestion.controllers)[0].applyLanguage("de"));
  await expect(page.getByRole("button", { name: "Start", exact: true })).toBeVisible();
  await page.locator('[data-mrq-action="start"]').click();
  await page.locator('[data-mrq-action="stop"]').click();
  await page.locator('[data-mrq-action="upload"]').click();
  await expect(page.locator("[data-mrq-status]")).toContainText("Ihre Aufnahme konnte nicht gespeichert werden.");
  await expect(page.locator("[data-mrq-status]")).toContainText("(Fehlercode: INVALID_MEDIA)");
});

test("upload client omits cookies and sends only the multipart upload contract", async ({ page }) => {
  await loadFixture(page);

  const request = await page.evaluate(async () => {
    let captured = null;
    const service = new window.MediaRecordingQuestion.UploadService({
      endpoint: "https://upload.test/api/v1/recordings",
      fetchImpl: async (_endpoint, options) => {
        captured = {
          credentials: options.credentials,
          headers: options.headers,
          fields: Array.from(options.body.keys()),
        };
        return new Response(
          JSON.stringify({
            success: true,
            file_reference: "rec_s1_contract_signature",
            file_name: "audio.webm",
            mime_type: "audio/webm",
            file_size: 10,
          }),
          { status: 201, headers: { "content-type": "application/json" } }
        );
      },
    });
    const root = document.querySelector("[data-mrq-root]");
    const controller = {
      root,
      config: {
        upload: { authToken: "signed-token" },
      },
      getPreparedUploadPayload() {
        return {
          attemptId: "attempt-contract",
          blob: new Blob(["media"], { type: "audio/webm" }),
          durationMs: 1234,
          fileName: "audio.webm",
          previousFileReference: "rec_s1_previous_signature",
        };
      },
    };

    await service.upload(controller);
    return captured;
  });

  expect(request.credentials).toBe("omit");
  expect(request.headers.Authorization).toBe("Bearer signed-token");
  expect(request.headers["Idempotency-Key"]).toBe("attempt-contract");
  expect(request.fields).toEqual(["file", "duration_ms", "previous_file_reference"]);
});

test("security configuration failure is shown without making an upload request", async ({ page }) => {
  let uploadRequests = 0;

  await routeUpload(page, async () => {
    uploadRequests += 1;
    return { status: 500, body: { success: false } };
  });

  await loadFixture(page, "audiorecording", {
    securityReady: false,
    configurationError:
      "Recording uploads are temporarily unavailable. Please contact the survey administrator.",
  });
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();

  await expect(page.locator("[data-mrq-status]")).toHaveText(
    "Recording uploads are temporarily unavailable. Please contact the survey administrator."
  );
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute("data-mrq-state", "upload_error");
  expect(uploadRequests).toBe(0);
});
