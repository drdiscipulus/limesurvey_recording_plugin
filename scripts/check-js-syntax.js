// SPDX-License-Identifier: GPL-3.0-only

"use strict";

const fs = require("fs");
const path = require("path");
const { spawnSync } = require("child_process");

const repoRoot = path.resolve(__dirname, "..");
const roots = ["plugin", "tests", "scripts"];
const files = [];

function collect(directory) {
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    if (["node_modules", "dist", "test-results"].includes(entry.name)) {
      continue;
    }
    const absolutePath = path.join(directory, entry.name);
    if (entry.isDirectory()) {
      collect(absolutePath);
    } else if (entry.isFile() && [".js", ".cjs"].includes(path.extname(entry.name))) {
      files.push(absolutePath);
    }
  }
}

for (const root of roots) {
  const directory = path.join(repoRoot, root);
  if (fs.existsSync(directory)) {
    collect(directory);
  }
}

for (const file of files.sort()) {
  const result = spawnSync(process.execPath, ["--check", file], {
    encoding: "utf8",
  });
  if (result.status !== 0) {
    process.stderr.write(result.stderr || result.stdout);
    process.exit(result.status || 1);
  }
}

process.stdout.write(`JavaScript syntax is valid (${files.length} files).\n`);
