<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

spl_autoload_register(function ($class) {
    $prefix = 'MediaRecordingUpload\\';

    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
