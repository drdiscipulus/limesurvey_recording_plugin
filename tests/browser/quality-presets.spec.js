// SPDX-License-Identifier: GPL-3.0-only

// The browser requests exactly the quality preset the plugin sends, and
// uploads what the devices delivered as "capture" metadata.
const { expect, test } = require("@playwright/test");
const { loadFixture, routeUpload, recordTake, uploadBodyText } = require("./support/recorder-fixture");

// The four presets as QualityPresets.php builds them (default numbers).
const AUDIO_STANDARD = { preset: "standard", bitsPerSecond: 48000, channelCount: 1, sampleRateHz: 48000, echoCancellation: true, noiseSuppression: true, autoGainControl: true };
const AUDIO_HIGH = { preset: "high", bitsPerSecond: 128000, channelCount: 1, sampleRateHz: 48000, echoCancellation: false, noiseSuppression: false, autoGainControl: false };
const VIDEO = {
  standard: { preset: "standard", width: 640, height: 360, frameRate: 24, videoBitsPerSecond: 500000, resolution: "360", videoBitrateKbps: 500 },
  high: { preset: "high", width: 1280, height: 720, frameRate: 30, videoBitsPerSecond: 2500000, resolution: "720", videoBitrateKbps: 2500 },
};

const cases = [
  { variant: "audiorecording", quality: "standard", media: { audio: AUDIO_STANDARD, video: {} }, audio: AUDIO_STANDARD, video: null },
  { variant: "audiorecording", quality: "high", media: { audio: AUDIO_HIGH, video: {} }, audio: AUDIO_HIGH, video: null },
  { variant: "videorecording", quality: "standard", media: { audio: AUDIO_STANDARD, video: VIDEO.standard }, audio: AUDIO_STANDARD, video: VIDEO.standard },
  { variant: "videorecording", quality: "high", media: { audio: AUDIO_STANDARD, video: VIDEO.high }, audio: AUDIO_STANDARD, video: VIDEO.high },
];

for (const preset of cases) {
  test(`${preset.variant} ${preset.quality}: requests the preset and uploads the delivered settings`, async ({ page }) => {
    let uploadBody = "";
    await routeUpload(page, async (request) => {
      uploadBody = uploadBodyText(request);
      return { body: { success: true, file_reference: "rec_preset_take_01", file_name: "p.webm", mime_type: "audio/webm", file_size: 10 } };
    });
    await loadFixture(page, preset.variant, { quality: preset.quality, media: preset.media });
    await recordTake(page);

    const request = await page.evaluate(() => window.__mediaRequests[0]);
    expect(request.audio).toEqual({
      channelCount: 1,
      sampleRate: 48000,
      echoCancellation: preset.audio.echoCancellation,
      noiseSuppression: preset.audio.noiseSuppression,
      autoGainControl: preset.audio.autoGainControl,
    });
    const options = await page.evaluate(() => window.__recorderOptions);
    expect(options.audioBitsPerSecond).toBe(preset.audio.bitsPerSecond);
    if (preset.video) {
      expect(request.video).toMatchObject({
        width: { ideal: preset.video.width }, height: { ideal: preset.video.height }, frameRate: { ideal: preset.video.frameRate },
      });
      expect(options.videoBitsPerSecond).toBe(preset.video.videoBitsPerSecond);
    } else {
      expect(request.video).toBe(false);
      expect(options.videoBitsPerSecond).toBeUndefined();
    }

    await page.getByRole("button", { name: "Save", exact: true }).click();
    await expect(page.locator("[data-mrq-status]")).toHaveText("Recording saved.");
    const capture = JSON.parse(/name="capture"\r\n\r\n([^\r]*)\r\n/.exec(uploadBody)[1]);
    expect(capture).toMatchObject({
      preset: preset.quality,
      sampleRate: 48000,
      channelCount: 1,
      echoCancellation: preset.audio.echoCancellation,
      noiseSuppression: preset.audio.noiseSuppression,
      autoGainControl: preset.audio.autoGainControl,
    });
    if (preset.video) {
      expect(capture).toMatchObject({ width: preset.video.width, height: preset.video.height, frameRate: preset.video.frameRate });
    }
  });
}
