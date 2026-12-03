<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

/*
 * Checks over the source files themselves.
 * Registered with test(); tests/run.php runs them.
 */
// A missing "use" only fails when the line runs, and Application's routes
// are not unit tested; so resolve every class name the sources use.
test('every class name used in the sources resolves', function (): void {
    $sources = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($sources as $file) {
        $code = (string) file_get_contents($file->getPathname());
        $namespace = preg_match('/^namespace ([^;]+);/m', $code, $match) ? $match[1] : '';
        $imports = array();
        preg_match_all('/^use ([A-Za-z\\\\]+);/m', $code, $uses);
        foreach ($uses[1] as $import) {
            $imports[substr((string) strrchr('\\' . $import, '\\'), 1)] = $import;
        }
        preg_match_all('/(?:new |catch \(|instanceof )\\\\?([A-Z][A-Za-z\\\\]*)|(?<![\w\\\\])([A-Z][A-Za-z\\\\]*)::(?!class\b)/', $code, $names);
        foreach (array_filter(array_merge($names[1], $names[2])) as $name) {
            if (in_array($name, array('self', 'static', 'parent'), true)) {
                continue;
            }
            $first = explode('\\', $name)[0];
            $class = isset($imports[$first]) ? $imports[$first] . substr($name, strlen($first)) : $namespace . '\\' . $name;
            $global = ltrim($name, '\\');
            assertTrue(
                class_exists($class) || interface_exists($class) || class_exists($global) || interface_exists($global),
                basename($file->getPathname()) . ' uses ' . $name . ', which does not resolve.'
            );
        }
    }
});
