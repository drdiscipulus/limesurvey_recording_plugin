// SPDX-License-Identifier: GPL-3.0-only

"use strict";

const fs = require("fs");
const path = require("path");

const repoRoot = path.resolve(__dirname, "..");
const ignoredDirectories = new Set([
  ".agents",
  ".codex",
  ".codex-notes",
  ".git",
  "dist",
  "node_modules",
  "playwright-report",
  "test-results",
]);

function collectMarkdownFiles(directory, files = []) {
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    if (entry.isDirectory() && ignoredDirectories.has(entry.name)) {
      continue;
    }

    const absolutePath = path.join(directory, entry.name);
    if (entry.isDirectory()) {
      collectMarkdownFiles(absolutePath, files);
    } else if (entry.isFile() && entry.name.toLowerCase().endsWith(".md")) {
      files.push(absolutePath);
    }
  }
  return files;
}

function stripFencedCode(markdown) {
  let insideFence = false;
  return markdown
    .split(/\r?\n/)
    .map((line) => {
      if (/^\s*```/.test(line)) {
        insideFence = !insideFence;
        return "";
      }
      return insideFence ? "" : line;
    })
    .join("\n");
}

function normalizeTarget(rawTarget) {
  let target = rawTarget.trim();
  if (target.startsWith("<") && target.endsWith(">")) {
    target = target.slice(1, -1);
  }

  target = target.split("#", 1)[0];
  try {
    return decodeURIComponent(target);
  } catch (_error) {
    return target;
  }
}

const failures = [];
for (const markdownPath of collectMarkdownFiles(repoRoot)) {
  const markdown = stripFencedCode(fs.readFileSync(markdownPath, "utf8"));
  const linkPattern = /!?\[[^\]]*\]\(([^)]+)\)/g;
  let match;

  while ((match = linkPattern.exec(markdown)) !== null) {
    const target = normalizeTarget(match[1]);
    if (
      target === "" ||
      target.startsWith("/") ||
      target.startsWith("#") ||
      /^[a-z][a-z0-9+.-]*:/i.test(target)
    ) {
      continue;
    }

    const resolved = path.resolve(path.dirname(markdownPath), target);
    if (!fs.existsSync(resolved)) {
      failures.push(
        `${path.relative(repoRoot, markdownPath)} -> ${target}`,
      );
    }
  }
}

if (failures.length > 0) {
  process.stderr.write(`Broken local Markdown links:\n${failures.join("\n")}\n`);
  process.exitCode = 1;
} else {
  process.stdout.write("Local Markdown links are valid.\n");
}
