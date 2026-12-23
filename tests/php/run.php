<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Plugin tests, without LimeSurvey. Run with: php tests/php/run.php
 *
 * The topic files run in this order in one scope: later files use the
 * fixtures of bootstrap.php and, where noted, state of earlier files.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/subject-and-grants.php';
require __DIR__ . '/answer-validation.php';
require __DIR__ . '/technical-check.php';
require __DIR__ . '/quality-presets.php';
require __DIR__ . '/recordings.php';
require __DIR__ . '/recording-questions.php';
require __DIR__ . '/storage-guard.php';
require __DIR__ . '/retention.php';
require __DIR__ . '/curl-transport.php';
require __DIR__ . '/recordings-list.php';
require __DIR__ . '/stored-answers.php';
require __DIR__ . '/asset-publisher.php';

echo 'Plugin security tests passed (' . $assertions . " assertions).\n";
