// SPDX-License-Identifier: GPL-3.0-only

const { defineConfig, devices } = require("@playwright/test");

module.exports = defineConfig({
  testDir: "./tests/browser",
  // Playwright cleans only its own artifacts, never integration Compose files
  // or extracted ZIP inputs that a running local container may still mount.
  outputDir: "./test-results/browser",
  timeout: 30_000,
  expect: {
    timeout: 5_000,
  },
  reporter: [["list"], ["html", { open: "never" }]],
  use: {
    actionTimeout: 5_000,
    trace: "on-first-retry",
  },
  projects: process.env.MRQ_CROSS_BROWSER === "1" ? [
    { name: "chrome", use: { ...devices["Desktop Chrome"], channel: "chrome" } },
    { name: "edge", use: { ...devices["Desktop Edge"], channel: "msedge" } },
    { name: "firefox", use: { ...devices["Desktop Firefox"] } },
    { name: "webkit", use: { ...devices["Desktop Safari"] } },
  ] : [
    {
      name: "chromium",
      use: { ...devices["Desktop Chrome"] },
    },
  ],
});
