<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Router of the local web server curl-transport.php starts: a recordings
 * list of 500 entries, an oversized error page, a download and one that
 * breaks off.
 */
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/error') {
    http_response_code(502);
    echo str_repeat('e', 300000);
} elseif ($path === '/interrupted') {
    // Announces more than it sends, like a service that stops in the middle.
    header('Content-Type: application/zip');
    header('Content-Length: 300000');
    echo str_repeat('i', 100000);
} elseif ($path === '/download') {
    header('Content-Type: audio/webm');
    echo str_repeat('d', 300000);
} else {
    header('Content-Type: application/json');
    echo json_encode(array('success' => true, 'pages' => 1, 'recordings' => array_map(function ($number) {
        return array('file_reference' => sprintf('rec_transport_%06d', $number), 'question_code' => 'VOICE', 'padding' => str_repeat('x', 700));
    }, range(1, 500))));
}
