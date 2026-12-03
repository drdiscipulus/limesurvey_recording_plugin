<?php

// SPDX-License-Identifier: GPL-3.0-only

/** Syntax check using the same PHP executable as the service tests. */
$root = dirname(__DIR__);
$directories = is_dir($root . '/plugin')
    ? array('plugin', 'tests/php', 'tests/integration', 'tests/support', 'dev/recordings-demo', 'upload-service/php')
    : array('plugins', 'tests/integration');
$count = 0;
foreach ($directories as $directory) {
    $path = $root . '/' . $directory;
    if (!is_dir($path)) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        ob_start();
        passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()), $status);
        $output = ob_get_clean();
        if ($status !== 0) {
            fwrite(STDERR, $output);
            exit($status);
        }
        $count++;
    }
}
echo "PHP syntax valid ($count files).\n";
