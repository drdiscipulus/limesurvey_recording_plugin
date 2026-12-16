// SPDX-License-Identifier: GPL-3.0-only

"use strict";

const fs = require("fs");
const path = require("path");

const repoRoot = path.resolve(__dirname, "..");
const version = fs.readFileSync(path.join(repoRoot, "VERSION"), "utf8").trim();

if (!/^\d+\.\d+\.\d+$/.test(version)) {
  throw new Error(`VERSION is not semantic: ${version}`);
}

const checks = [
  {
    path: "plugin/MediaRecordingQuestion/config.xml",
    pattern: new RegExp(`<version>${version.replace(/\./g, "\\.")}</version>`),
  },
  ...["mediarecording_audio", "mediarecording_video"].map((theme) => ({
    path: `plugin/MediaRecordingQuestion/question-themes/${theme}/survey/questions/answer/shortfreetext/config.xml`,
    pattern: new RegExp(`<version>${version.replace(/\./g, "\\.")}</version>`),
  })),
  {
    path: "upload-service/openapi.yaml",
    pattern: new RegExp(`^  version: ${version.replace(/\./g, "\\.")}$`, "m"),
  },
  // The upload-service image is tagged with the release, so a rollback can
  // start the previous image again.
  ...[
    "deploy/ubuntu-traefik-limesurvey/docker-compose.media-recording.yaml",
    "deploy/ubuntu-traefik-limesurvey/docker-compose.limesurvey-with-media-recording.yaml",
    "dev/demo/docker-compose.yml",
  ].map((composePath) => ({
    path: composePath,
    pattern: new RegExp(`^(?![\\s\\S]*limesurvey-media-recording-upload:(?!${version.replace(/\./g, "\\.")}\\b))[\\s\\S]*limesurvey-media-recording-upload:${version.replace(/\./g, "\\.")}\\b`),
  })),
];

const failures = checks.filter((check) => {
  const contents = fs.readFileSync(path.join(repoRoot, check.path), "utf8");
  return !check.pattern.test(contents);
});

if (failures.length > 0) {
  throw new Error(
    `Component versions do not match ${version}: ${failures
      .map((failure) => failure.path)
      .join(", ")}`,
  );
}

process.stdout.write(`All component versions match ${version}.\n`);
