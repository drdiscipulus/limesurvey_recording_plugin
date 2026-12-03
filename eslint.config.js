// SPDX-License-Identifier: GPL-3.0-only

// ESLint for all JavaScript in the repository (npm run lint:js, part of
// scripts/test.ps1). Only correctness rules: formatting follows
// .editorconfig, and the existing style is kept as it is.
const js = require("@eslint/js");
const globals = require("globals");

module.exports = [
  {
    ignores: ["node_modules/**", "test-results/**", "playwright-report/**", "dist/**", "dev/*/data/**", "dev/*/tmp/**"],
  },
  js.configs.recommended,
  {
    // Browser scripts of the plugin: plain scripts (no modules, no build
    // step) that share window.MediaRecordingQuestion.
    files: ["plugin/**/*.js"],
    languageOptions: {
      ecmaVersion: 2020,
      sourceType: "script",
      globals: { ...globals.browser },
    },
  },
  {
    // Tests, scripts and dev tools run in Node; Playwright callbacks also
    // run in the page, so browser globals are allowed there too.
    files: ["tests/**/*.{js,cjs}", "scripts/**/*.js", "dev/**/*.{js,cjs}", "*.js"],
    languageOptions: {
      ecmaVersion: 2022,
      sourceType: "commonjs",
      globals: { ...globals.node, ...globals.browser },
    },
  },
  {
    rules: {
      // Unused catch bindings and leading underscores mark intent.
      "no-unused-vars": ["error", { caughtErrors: "none", argsIgnorePattern: "^_" }],
    },
  },
];
