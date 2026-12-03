<?php

// SPDX-License-Identifier: GPL-3.0-only

/*
 * PHP code style (PSR-12) for the plugin, the upload service, the tests and
 * the dev fixtures. scripts/test.ps1 checks it in a container; to apply it:
 *
 *   docker run --rm -v "${PWD}:/code" -w /code ghcr.io/php-cs-fixer/php-cs-fixer:3-php8.4 fix
 *
 * Arrays keep the long array() syntax the plugin has always used; only
 * non-risky fixers are enabled, so applying the style never changes
 * behaviour.
 */
$finder = PhpCsFixer\Finder::create()
    ->in(array(
        __DIR__ . '/plugin',
        __DIR__ . '/upload-service/php',
        __DIR__ . '/tests',
        __DIR__ . '/dev/recordings-demo',
        __DIR__ . '/scripts',
    ))
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules(array(
        '@PSR12' => true,
        'array_syntax' => array('syntax' => 'long'),
    ))
    ->setFinder($finder);
