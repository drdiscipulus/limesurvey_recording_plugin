// SPDX-License-Identifier: GPL-3.0-only

// upload-service/openapi.yaml lists exactly the error codes and page sizes the
// upload service knows, and docs/admin/troubleshooting.md explains every code
// a respondent can see.
"use strict";

const assert = require("assert");
const fs = require("fs");
const path = require("path");

const repoRoot = path.resolve(__dirname, "..");
const read = (file) => fs.readFileSync(path.join(repoRoot, file), "utf8");
const sources = fs.readdirSync(path.join(repoRoot, "upload-service/php/src"), { recursive: true })
  .filter((file) => file.endsWith(".php"))
  .map((file) => [file, read(path.join("upload-service/php/src", file))]);
const contract = read("upload-service/openapi.yaml");

const codesIn = (files) => [...new Set(files.flatMap(([, source]) => [
  ...source.matchAll(/HttpException\(\s*\d+,\s*'([A-Z_]+)'/g),
  ...source.matchAll(/'error_code' => '([A-Z_]+)'/g),
].map((match) => match[1])))].sort();

const listed = contract.match(/ {8}error_code:\n(?: {10}.*\n)*? {10}enum:\n((?: {12}- [A-Z_]+\n)+)/);
assert.ok(listed, "openapi.yaml lists the error codes");
assert.deepStrictEqual(listed[1].match(/[A-Z_]+/g).sort(), codesIn(sources), "error codes in openapi.yaml and in the sources");

const sizes = (text) => text.split(",").map(Number);
const pageSizes = sources.map(([, source]) => source.match(/PAGE_SIZES = array\(([\d, ]+)\)/)).find(Boolean);
const listedSizes = contract.match(/name: per_page\n(?: {10}.*\n)*? {10}schema: \{type: integer, enum: \[([\d, ]+)\]/);
assert.ok(pageSizes && listedSizes, "page sizes found");
assert.deepStrictEqual(sizes(listedSizes[1]), sizes(pageSizes[1]), "page sizes in openapi.yaml and in the sources");

// Admin codes reach LimeSurvey only; the others are shown to respondents,
// except those only a client other than the recorder can cause.
const RARE = ["INVALID_REQUEST", "DELETE_FORBIDDEN", "DELETE_CONFLICT", "DELETE_FAILED", "NOT_FOUND", "RECORDING_NOT_FOUND", "INTERNAL_ERROR", "STORAGE_ERROR"];
const guide = read("docs/admin/troubleshooting.md");
const missing = codesIn(sources.filter(([file]) => !file.startsWith("Admin")))
  .filter((code) => !code.startsWith("ADMIN_") && !RARE.includes(code) && !guide.includes(`\`${code}\``));
assert.deepStrictEqual(missing, [], "error codes missing in docs/admin/troubleshooting.md");

console.log("The API contract matches the sources.");
