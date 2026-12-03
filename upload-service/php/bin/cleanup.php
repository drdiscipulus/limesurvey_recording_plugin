<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Config;
use MediaRecordingUpload\Service\CleanupService;

require dirname(__DIR__) . '/src/autoload.php';

$options = getopt('', array('once', 'dry-run', 'help'));
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php bin/cleanup.php --once [--dry-run]\n");
    exit(0);
}
if (!isset($options['once'])) {
    fwrite(STDERR, "Refusing to run without the explicit --once flag.\n");
    exit(2);
}

try {
    $stats = (new CleanupService(new Config()))->run(isset($options['dry-run']));
    fwrite(STDOUT, json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit((int) $stats['errors'] === 0 ? 0 : 1);
} catch (Throwable $exception) {
    fwrite(STDERR, '[MediaRecordingCleanup] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
