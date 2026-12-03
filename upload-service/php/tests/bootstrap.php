<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\Http\Response;
use MediaRecordingUpload\Security\AdminGrantGuard;
use MediaRecordingUpload\Security\Base64Url;
use MediaRecordingUpload\Service\RecordingStorage;

/*
 * Shared set-up of the upload-service tests: autoloader, assertion
 * functions, helpers that build grants, requests and stored recordings,
 * and the environment the tests start from. Zero dependencies, so the
 * tests run in the plain service image.
 */
require dirname(__DIR__) . '/src/autoload.php';

$tests = array();
$assertions = 0;
$temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'media-recording-tests-' . bin2hex(random_bytes(6));
@mkdir($temporaryRoot, 0770, true);

function test(string $name, callable $callback): void
{
    global $tests;
    $tests[$name] = $callback;
}

function assertTrue(bool $condition, string $message = 'Expected condition to be true.'): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param mixed $expected @param mixed $actual */
function assertSame($expected, $actual, string $message = ''): void
{
    global $assertions;
    $assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException($message !== '' ? $message : sprintf(
            "Expected %s, got %s.",
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function assertThrows(callable $callback, string $class, ?string $errorCode = null): void
{
    global $assertions;
    $assertions++;
    try {
        $callback();
    } catch (Throwable $exception) {
        if (!$exception instanceof $class) {
            throw new RuntimeException('Expected ' . $class . ', got ' . get_class($exception) . '.');
        }
        if ($errorCode !== null && (!$exception instanceof HttpException || $exception->getErrorCode() !== $errorCode)) {
            throw new RuntimeException('Expected error code ' . $errorCode . '.');
        }
        return;
    }

    throw new RuntimeException('Expected exception ' . $class . '.');
}

function env(string $name, ?string $value): void
{
    putenv($value === null ? $name : $name . '=' . $value);
}


function responseSubject(string $character = 's'): string
{
    return str_repeat($character, 43);
}

function signedGrant(array $claims, string $secret): string
{
    $header = Base64Url::encode((string) json_encode(array('alg' => 'HS256', 'typ' => 'MRQ')));
    $payload = Base64Url::encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));

    return $header . '.' . $payload . '.' . Base64Url::encode(hash_hmac('sha256', $header . '.' . $payload, $secret, true));
}

function webmFixture(string $path): void
{
    file_put_contents($path, "\x1A\x45\xDF\xA3" . str_repeat("\0", 60));
}

function removeTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($path);
}

$secret = str_repeat('test-secret-', 4);
env('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET', $secret);
env('MEDIA_RECORDING_ALLOWED_ORIGINS', 'https://survey.example.test');
env('MEDIA_RECORDING_STORAGE_ROOT', $temporaryRoot . DIRECTORY_SEPARATOR . 'recordings');
env('MEDIA_RECORDING_STATE_ROOT', $temporaryRoot . DIRECTORY_SEPARATOR . 'state');
env('MEDIA_RECORDING_MIN_FREE_BYTES', '0');
env('MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT', '2');
env('MEDIA_RECORDING_RETENTION_DAYS', '1');
// ffmpeg has its own test (media-processing.php); the others store bytes as received.
env('MEDIA_RECORDING_MEDIA_PROCESSING', '0');

function adminGrant(array $overrides, string $secret, string $type = 'MRQ-ADMIN', ?string $key = null): string
{
    $now = time();
    $claims = array_merge(array(
        'iss' => 'MediaRecordingQuestion', 'aud' => 'mrq-admin', 'ver' => 1, 'iat' => $now, 'exp' => $now + 60,
        'jti' => Base64Url::encode(random_bytes(16)), 'sid' => '123', 'act' => 'list', 'uid' => '7',
    ), $overrides);
    $header = Base64Url::encode((string) json_encode(array('alg' => 'HS256', 'typ' => $type)));
    $payload = Base64Url::encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
    $signingKey = $key ?? AdminGrantGuard::signingKey($secret);

    return $header . '.' . $payload . '.' . Base64Url::encode(hash_hmac('sha256', $header . '.' . $payload, $signingKey, true));
}

function adminRequest(string $method, string $path, string $token, array $query = array(), array $server = array()): Request
{
    return Request::fromArrays($method, $path, array(), array(), $server + array('HTTP_AUTHORIZATION' => 'Bearer ' . $token), $query);
}

/** POST /recordings.zip of a survey with form fields (question_id goes into the query). */
function archiveRequest(string $surveyId, array $fields, string $secret): Request
{
    $query = isset($fields['question_id']) ? array('question_id' => $fields['question_id']) : array();
    unset($fields['question_id']);

    return Request::fromArrays(
        'POST',
        '/api/v1/admin/surveys/' . $surveyId . '/recordings.zip',
        $fields,
        array(),
        array('HTTP_AUTHORIZATION' => 'Bearer ' . adminGrant(array('sid' => $surveyId, 'act' => 'download'), $secret)),
        $query
    );
}

/** Response body as a string; streamed bodies are written to php://temp. */
function responseBody(Response $response): string
{
    $handle = fopen('php://temp', 'w+b');
    $response->writeBody($handle);
    rewind($handle);
    $body = (string) stream_get_contents($handle);
    fclose($handle);

    return $body;
}

/** Independent ZIP reader for the tests (the PHP image has no zip extension). */
function readZip(string $zip): array
{
    $eocd = strrpos($zip, "\x50\x4b\x05\x06");
    assertTrue($eocd !== false, 'ZIP has an end of central directory record.');
    $end = unpack('Vsig/vdisk/vcddisk/vcount/vtotal/Vsize/Voffset/vcomment', substr($zip, $eocd, 22));
    $count = $end['total'];
    $offset = $end['offset'];
    if ($end['offset'] === 0xFFFFFFFF || $end['total'] === 0xFFFF) {
        $locator = unpack('Vsig/Vdisk/Precord/Vdisks', substr($zip, $eocd - 20, 20));
        assertSame(0x07064b50, $locator['sig']);
        $record = unpack('Vsig/Psize/vmade/vneed/Vdisk/Vcddisk/Pcount/Ptotal/Pcdsize/Pcdoffset', substr($zip, $locator['record'], 56));
        assertSame(0x06064b50, $record['sig']);
        $count = $record['total'];
        $offset = $record['cdoffset'];
    }
    $files = array();
    for ($i = 0; $i < $count; $i++) {
        $header = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vname/vextra/vcomment/vdisk/vint/Vext/Voffset', substr($zip, $offset, 46));
        assertSame(0x02014b50, $header['sig']);
        $name = substr($zip, $offset + 46, $header['name']);
        $extra = substr($zip, $offset + 46 + $header['name'], $header['extra']);
        $size = $header['usize'];
        $local = $header['offset'];
        if ($extra !== '') {
            $fields = unpack('vid/vlength', substr($extra, 0, 4));
            assertSame(0x0001, $fields['id']);
            $position = 4;
            if ($size === 0xFFFFFFFF) {
                $size = unpack('P', substr($extra, $position, 8))[1];
                $position += 16;
            }
            if ($local === 0xFFFFFFFF) {
                $local = unpack('P', substr($extra, $position, 8))[1];
            }
        }
        $localHeader = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vname/vextra', substr($zip, $local, 30));
        assertSame(0x04034b50, $localHeader['sig']);
        assertSame(0, $localHeader['method']);
        $data = substr($zip, $local + 30 + $localHeader['name'] + $localHeader['extra'], $size);
        assertSame($header['crc'], crc32($data), 'CRC-32 of ' . $name);
        $files[$name] = $data;
        $offset += 46 + $header['name'] + $header['extra'] + $header['comment'];
    }

    return $files;
}

/** Store one recording through the normal upload path and return its metadata. */
function sortedKeys(array $values): array
{
    ksort($values);

    return $values;
}

function storeRecording(string $root, string $surveyId, string $questionId, string $code, string $bytes, string $previous = ''): array
{
    static $counter = 0;
    $counter++;
    $path = $root . DIRECTORY_SEPARATOR . 'admin-fixture-' . $counter . '.webm';
    file_put_contents($path, "\x1A\x45\xDF\xA3" . $bytes);
    $storage = new RecordingStorage(new Config());
    $stored = $storage->storeUpload(array(
        'grant_id' => 'grant_admin_' . $counter, 'grant_expires_at' => time() + 600,
        'survey_id' => $surveyId, 'question_id' => $questionId, 'question_code' => $code,
        'media_type' => 'audio', 'subject' => responseSubject(),
        'duration_ms' => 1500, 'mime_type' => 'audio/webm',
        'actual_file_size' => filesize($path), 'tmp_name' => $path,
        'replace_existing' => $previous !== '', 'previous_file_reference' => $previous, 'file_sha256' => hash_file('sha256', $path),
        'previous_reference_authorization' => $previous !== '' ? 'subject' : '', 'idempotency_key' => 'admin-fixture-' . $counter,
    ));

    return $storage->loadMetadata($stored['file_reference']);
}

// The environment every test starts from; single tests change and restore it.
$secret = str_repeat('test-secret-', 4);
env('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET', $secret);
env('MEDIA_RECORDING_ALLOWED_ORIGINS', 'https://survey.example.test');
env('MEDIA_RECORDING_STORAGE_ROOT', $temporaryRoot . DIRECTORY_SEPARATOR . 'recordings');
env('MEDIA_RECORDING_STATE_ROOT', $temporaryRoot . DIRECTORY_SEPARATOR . 'state');
env('MEDIA_RECORDING_MIN_FREE_BYTES', '0');
env('MEDIA_RECORDING_MAX_UPLOADS_PER_GRANT', '2');
env('MEDIA_RECORDING_RETENTION_DAYS', '1');
// ffmpeg has its own test (media-processing.php); the others store bytes as received.
env('MEDIA_RECORDING_MEDIA_PROCESSING', '0');
