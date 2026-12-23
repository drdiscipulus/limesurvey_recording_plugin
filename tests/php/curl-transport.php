<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * CurlTransport against a real HTTP server (PHP's built-in one, answering
 * with support/transport-server.php): long recordings lists arrive complete,
 * error bodies stay bounded, downloads are streamed. The other client tests
 * replace the transport, so only this file sees its buffering (issue #6).
 * Included by run.php.
 */
$port = 0;
$probe = stream_socket_server('tcp://127.0.0.1:0');
if ($probe !== false) {
    $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
}
$server = proc_open(
    array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/support/transport-server.php'),
    array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')),
    $serverPipes
);
register_shutdown_function(function () use ($server) {
    proc_terminate($server);
});
for ($attempt = 0; $attempt < 100 && @fsockopen('127.0.0.1', $port) === false; $attempt++) {
    usleep(50000);
}

$client = new MediaRecordingQuestion_RecordingsClient('http://127.0.0.1:' . $port, function () {
    return 'grant';
});
$list = $client->listRecordings(42, array('per_page' => MediaRecordingQuestion_RecordingsClient::MAX_PAGE_SIZE));
assertSameValue(500, count($list['recordings']), 'A full page of recordings arrives complete.');
assertSameValue(true, strlen(json_encode($list)) > 4 * MediaRecordingQuestion_CurlTransport::MAX_ERROR_BODY_BYTES, 'The list is far longer than the limit for error bodies.');

$transport = new MediaRecordingQuestion_CurlTransport();
$error = $transport('GET', 'http://127.0.0.1:' . $port . '/error', array(), null, null, 5);
assertSameValue(array(502, MediaRecordingQuestion_CurlTransport::MAX_ERROR_BODY_BYTES), array($error['status'], strlen($error['body'])), 'Error bodies are cut.');

$relayed = array();
$received = 0;
$streamed = $transport('GET', 'http://127.0.0.1:' . $port . '/download', array(), function (array $headers) use (&$relayed) {
    $relayed = $headers;
}, function ($chunk) use (&$received) {
    $received += strlen($chunk);
}, 5);
assertSameValue(array(200, '', 300000), array($streamed['status'], $streamed['body'], $received), 'Downloads are passed on and not buffered.');
assertSameValue('audio/webm', $relayed['content-type'] ?? '', 'The download headers are relayed.');

$interrupted = '';
try {
    $transport('GET', 'http://127.0.0.1:' . $port . '/interrupted', array(), function () {
    }, function () {
    }, 5);
} catch (MediaRecordingQuestion_RecordingsException $exception) {
    $interrupted = $exception->getErrorCode();
}
assertSameValue('INTERRUPTED', $interrupted, 'A download that breaks off is a failure, not a short file.');
