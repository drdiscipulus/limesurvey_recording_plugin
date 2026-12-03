// SPDX-License-Identifier: GPL-3.0-only

// Same-tab recovery of saved and pending replacement references.
const { expect, test } = require("@playwright/test");
const {
  loadFixture,
  routeUpload,
  useSurveyOrigin,
  uploadBodyText,
} = require("./support/recorder-fixture");

test("reload restores a pending replacement against its exact rendered base", async ({ page }) => {
  await useSurveyOrigin(page);
  let requestCount = 0;
  const baseReference = "rec_s1_server_rendered_base_signature";
  const firstReplacement = "rec_s1_pending_replacement_signature";
  const secondReplacement = "rec_s1_chained_replacement_signature";

  await routeUpload(page, async (request) => {
    requestCount += 1;
    const requestBody = uploadBodyText(request);

    expect(requestBody).toContain(
      requestCount === 1 ? baseReference : firstReplacement
    );

    return {
      body: {
        success: true,
        file_reference: requestCount === 1 ? firstReplacement : secondReplacement,
        file_name: "audio.webm",
        mime_type: "audio/webm",
        file_size: 10,
      },
    };
  });

  await loadFixture(page, "audiorecording", {
    answerValue: baseReference,
    responseSubject: "subject-reload",
  });
  await page.getByRole("button", { name: "Replace" }).click();
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(firstReplacement);

  // LimeSurvey has not received Next yet and therefore still renders the old
  // answer. The new controller must recover the committed replacement.
  await loadFixture(page, "audiorecording", {
    answerValue: baseReference,
    responseSubject: "subject-reload",
  });
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(firstReplacement);
  await expect(page.locator("[data-mrq-root]")).toHaveAttribute(
    "data-mrq-state",
    "upload_success"
  );

  // A second re-record before Next keeps the original rendered base so another
  // reload can recover the newest committed file rather than a deleted middle one.
  await page.getByRole("button", { name: "Replace" }).click();
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(secondReplacement);

  await loadFixture(page, "audiorecording", {
    answerValue: baseReference,
    responseSubject: "subject-reload",
  });
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(secondReplacement);

  // Once the server renders the newest reference, the recovery marker is spent.
  await loadFixture(page, "audiorecording", {
    answerValue: secondReplacement,
    responseSubject: "subject-reload",
  });
  const pendingAfterCatchUp = await page.evaluate(() =>
    window.MediaRecordingQuestion.controllers["101"].recovery.getPendingReplacementRecovery()
  );
  expect(pendingAfterCatchUp).toBeNull();
  expect(requestCount).toBe(2);
});

test("pending replacement never overrides another subject or server value", async ({ page }) => {
  await useSurveyOrigin(page);
  const baseReference = "rec_s1_isolation_base_signature";
  const replacementReference = "rec_s1_isolation_replacement_signature";

  await routeUpload(page, async () => ({
    body: {
      success: true,
      file_reference: replacementReference,
      file_name: "audio.webm",
      mime_type: "audio/webm",
      file_size: 10,
    },
  }));

  await loadFixture(page, "audiorecording", {
    answerValue: baseReference,
    responseSubject: "subject-original",
  });
  await page.getByRole("button", { name: "Replace" }).click();
  await page.getByRole("button", { name: "Start" }).click();
  await page.getByRole("button", { name: "Finish" }).click();
  await page.locator('[data-mrq-action="upload"]').click();
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(replacementReference);

  await loadFixture(page, "audiorecording", {
    answerValue: baseReference,
    responseSubject: "subject-unrelated",
  });
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(baseReference);

  const unrelatedServerReference = "rec_s1_unrelated_server_value_signature";
  await loadFixture(page, "audiorecording", {
    answerValue: unrelatedServerReference,
    responseSubject: "subject-original",
  });
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(unrelatedServerReference);
  expect(
    await page.evaluate(() =>
      window.MediaRecordingQuestion.controllers["101"].recovery.getPendingReplacementRecovery()
    )
  ).toBeNull();

  // The stale base must not resurrect after the unrelated value consumed the marker.
  await loadFixture(page, "audiorecording", {
    answerValue: baseReference,
    responseSubject: "subject-original",
  });
  await expect(page.locator("[data-mrq-file-ref]")).toHaveValue(baseReference);
});

test("session recovery keys are isolated by opaque response subject", async ({ page }) => {
  await useSurveyOrigin(page);
  await loadFixture(page, "audiorecording", { responseSubject: "subject-a" });

  const result = await page.evaluate(() => {
    const controller = window.MediaRecordingQuestion.controllers["101"];
    const fileKeyA = controller.recovery.getPersistedFileReferenceStorageKey();
    const dirtyKeyA = controller.recovery.getDirtyAttemptStorageKey();
    window.sessionStorage.setItem(fileKeyA, "rec_s1_subject_a_signature");
    window.sessionStorage.setItem(dirtyKeyA, "1");

    controller.refreshConfig({
      questionId: 101,
      surveyId: 555,
      questionCode: "audio_q",
      variant: "audiorecording",
      upload: {
        endpoint: "https://upload.test/api/v1/recordings",
        responseSubject: "subject-b",
        authToken: "signed-token",
      },
    });

    return {
      fileKeyA,
      fileKeyB: controller.recovery.getPersistedFileReferenceStorageKey(),
      dirtyKeyA,
      dirtyKeyB: controller.recovery.getDirtyAttemptStorageKey(),
      recoveredForB: controller.recovery.getPersistedFileReference(),
      dirtyForB: controller.recovery.hasDirtyAttemptMarker(),
    };
  });

  expect(result.fileKeyA).not.toBe(result.fileKeyB);
  expect(result.dirtyKeyA).not.toBe(result.dirtyKeyB);
  expect(result.recoveredForB).toBe("");
  expect(result.dirtyForB).toBe(false);
  expect(result.fileKeyA).not.toContain("respondent");
  expect(result.fileKeyA).not.toContain("token");
});
