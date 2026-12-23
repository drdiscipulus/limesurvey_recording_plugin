<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

/*
 * Upload-service tests. Run with: php upload-service/php/tests/run.php
 * (scripts/test.ps1 runs them inside the service image, which has ffmpeg).
 *
 * Each topic file registers its tests with test(); they run in the order
 * below and share the temporary storage root of bootstrap.php.
 */

require __DIR__ . '/bootstrap.php';

require __DIR__ . '/grants.php';
require __DIR__ . '/uploads.php';
require __DIR__ . '/storage.php';
require __DIR__ . '/admin.php';
require __DIR__ . '/ownership.php';
require __DIR__ . '/scale.php';
require __DIR__ . '/limits.php';
require __DIR__ . '/source-integrity.php';
require __DIR__ . '/media-processing.php';

$failures = array();
foreach ($tests as $name => $callback) {
    try {
        $callback();
        fwrite(STDOUT, "PASS  {$name}\n");
    } catch (Throwable $exception) {
        $failures[] = $name . ': ' . $exception->getMessage();
        fwrite(STDOUT, "FAIL  {$name}\n");
    }
}

removeTree($temporaryRoot);

fwrite(STDOUT, sprintf("\n%d tests, %d assertions, %d failures\n", count($tests), $assertions, count($failures)));
foreach ($failures as $failure) {
    fwrite(STDERR, $failure . PHP_EOL);
}

exit($failures === array() ? 0 : 1);
