<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Config;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Security\SignedFileReference;
use MediaRecordingUpload\Service\UploadValidator;

/*
 * Upload validation and re-record chains (UploadValidator).
 * Registered with test(); tests/run.php runs them.
 */
test('upload validation derives context from the grant and checks container bytes', function () use ($temporaryRoot): void {
    $path = $temporaryRoot . DIRECTORY_SEPARATOR . 'valid.webm';
    webmFixture($path);
    $grant = array(
        'grant_id' => 'grant_12345678', 'expires_at' => time() + 600,
        'survey_id' => '123', 'question_id' => '456', 'question_code' => 'AUDIO1',
        'media_type' => 'audio', 'subject' => responseSubject(), 'previous_file_reference' => '',
    );
    $request = Request::fromArrays('POST', '/', array(
        'duration_ms' => '1500',
        'survey_id' => 'tampered',
        'attempt_id' => str_repeat('x', 1000),
    ), array('file' => array(
        'name' => 'recording.webm', 'type' => 'audio/webm', 'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK, 'size' => filesize($path),
    )), array(
        'CONTENT_TYPE' => 'multipart/form-data; boundary=test',
        'HTTP_IDEMPOTENCY_KEY' => 'attempt_12345678',
    ));
    $validated = (new UploadValidator(new Config()))->validateUploadRequest($request, $grant);
    assertSame('123', $validated['survey_id']);
    assertSame('audio/webm', $validated['mime_type']);
    assertSame('attempt_12345678', $validated['idempotency_key']);


    // iOS Safari can report the requested WebM type while writing MP4.
    $mp4Path = $temporaryRoot . DIRECTORY_SEPARATOR . 'safari.webm';
    file_put_contents($mp4Path, "\0\0\0\x1Cftypiso5" . str_repeat("\0", 52));
    $mismatchRequest = Request::fromArrays('POST', '/', array('duration_ms' => '10'), array('file' => array(
        'name' => 'safari.webm', 'type' => 'audio/webm;codecs=opus', 'tmp_name' => $mp4Path, 'error' => 0,
    )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'attempt_mp4_12345'));
    assertSame('audio/mp4', (new UploadValidator(new Config()))->validateUploadRequest($mismatchRequest, $grant)['mime_type']);

    // Every name phones and computers use for the same container.
    foreach (array('video/mp4', 'audio/x-m4a', 'audio/mp4;codecs=mp4a.40.2', 'audio/mp4a-latm') as $index => $declared) {
        $named = Request::fromArrays('POST', '/', array('duration_ms' => '10'), array('file' => array(
            'name' => 'phone.m4a', 'type' => $declared, 'tmp_name' => $mp4Path, 'error' => 0,
        )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'attempt_named_' . $index));
        assertSame('audio/mp4', (new UploadValidator(new Config()))->validateUploadRequest($named, $grant)['mime_type'], $declared);
    }
    $foreignType = Request::fromArrays('POST', '/', array('duration_ms' => '10'), array('file' => array(
        'name' => 'page.html', 'type' => 'text/html', 'tmp_name' => $path, 'error' => 0,
    )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'attempt_foreign_type'));
    assertThrows(fn () => (new UploadValidator(new Config()))->validateUploadRequest($foreignType, $grant), HttpException::class, 'UNSUPPORTED_MEDIA_TYPE');

    $videoGrant = $grant;
    $videoGrant['media_type'] = 'video';
    $oggPath = $temporaryRoot . DIRECTORY_SEPARATOR . 'audio.ogg';
    file_put_contents($oggPath, 'OggS' . str_repeat("\0", 60));
    $oggVideoRequest = Request::fromArrays('POST', '/', array('duration_ms' => '10'), array('file' => array(
        'name' => 'audio.ogg', 'type' => 'video/webm', 'tmp_name' => $oggPath, 'error' => 0,
    )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'attempt_ogg_12345'));
    assertThrows(
        fn () => (new UploadValidator(new Config()))->validateUploadRequest($oggVideoRequest, $videoGrant),
        HttpException::class,
        'INVALID_MEDIA'
    );

    $badPath = $temporaryRoot . DIRECTORY_SEPARATOR . 'fake.webm';
    file_put_contents($badPath, str_repeat('not-media', 8));
    $badRequest = Request::fromArrays('POST', '/', array('duration_ms' => '10'), array('file' => array(
        'name' => 'fake.webm', 'type' => 'audio/webm', 'tmp_name' => $badPath, 'error' => 0,
    )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'attempt_87654321'));
    assertThrows(
        fn () => (new UploadValidator(new Config()))->validateUploadRequest($badRequest, $grant),
        HttpException::class,
        'INVALID_MEDIA'
    );

    $oversizedRequest = Request::fromArrays('POST', '/', array(), array(), array(
        'CONTENT_TYPE' => 'multipart/form-data',
        'CONTENT_LENGTH' => (string) (11 * 1024 * 1024),
        'HTTP_IDEMPOTENCY_KEY' => 'attempt_oversized',
    ));
    assertThrows(
        fn () => (new UploadValidator(new Config()))->validateUploadRequest($oversizedRequest, $grant),
        HttpException::class,
        'FILE_TOO_LARGE'
    );
});

test('re-record chains accept only references bound to the same response subject', function () use ($temporaryRoot): void {
    $references = new SignedFileReference(new Config());
    $ownReference = $references->create('123', '456', responseSubject());
    $otherReference = $references->create('123', '456', responseSubject('o'));
    $grant = array(
        'grant_id' => 'grant_chain_123', 'expires_at' => time() + 600,
        'survey_id' => '123', 'question_id' => '456', 'question_code' => 'AUDIO1',
        'media_type' => 'audio', 'subject' => responseSubject(), 'previous_file_reference' => '',
    );

    $makeRequest = function (string $previous, string $fixtureName) use ($temporaryRoot): Request {
        $path = $temporaryRoot . DIRECTORY_SEPARATOR . $fixtureName;
        webmFixture($path);
        return Request::fromArrays('POST', '/', array(
            'duration_ms' => '100', 'previous_file_reference' => $previous,
        ), array('file' => array(
            'name' => 'recording.webm', 'type' => 'audio/webm', 'tmp_name' => $path, 'error' => 0,
        )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'chain_key_' . $fixtureName));
    };

    $validated = (new UploadValidator(new Config(), $references))->validateUploadRequest(
        $makeRequest($ownReference, 'own.webm'),
        $grant
    );
    assertSame($ownReference, $validated['previous_file_reference']);
    assertThrows(
        fn () => (new UploadValidator(new Config(), $references))->validateUploadRequest(
            $makeRequest($otherReference, 'other.webm'),
            $grant
        ),
        HttpException::class,
        'REPLACEMENT_CONFLICT'
    );
});
