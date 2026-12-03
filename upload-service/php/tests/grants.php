<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Config;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Security\AuthGuard;

/*
 * Configuration readiness and upload grants (AuthGuard).
 * Registered with test(); tests/run.php runs them.
 */
test('configuration fails closed and enforces separate private state', function () use ($temporaryRoot, $secret): void {
    env('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET', 'short');
    env('MEDIA_RECORDING_ALLOWED_ORIGINS', null);
    $problems = (new \MediaRecordingUpload\Readiness(new Config()))->problems();
    assertTrue(count($problems) >= 2);

    env('MEDIA_RECORDING_UPLOAD_SIGNING_SECRET', $secret);
    env('MEDIA_RECORDING_ALLOWED_ORIGINS', 'https://survey.example.test');
    env('MEDIA_RECORDING_STATE_ROOT', getenv('MEDIA_RECORDING_STORAGE_ROOT') . DIRECTORY_SEPARATOR . 'private');
    assertTrue(in_array('Media and private state roots must be separate directories.', (new \MediaRecordingUpload\Readiness(new Config()))->problems(), true));

    env('MEDIA_RECORDING_STATE_ROOT', $temporaryRoot . DIRECTORY_SEPARATOR . 'state');
    assertSame(array(), (new \MediaRecordingUpload\Readiness(new Config()))->problems());
    assertTrue((new Config())->isAllowedOrigin('https://survey.example.test/'));
    assertTrue(!(new Config())->isAllowedOrigin('https://evil.example.test'));
});

test('version-2 grants are authoritative and require bearer transport', function () use ($secret): void {
    $claims = array(
        'iss' => 'MediaRecordingQuestion',
        'ver' => 2,
        'iat' => time(),
        'exp' => time() + 600,
        'jti' => 'grant_12345678',
        'sid' => '123',
        'qid' => '456',
        'qcode' => 'AUDIO1',
        'med' => 'audio',
        'sub' => responseSubject(),
        'previous_ref' => 'rec_saved_reference',
    );
    $token = signedGrant($claims, $secret);
    $request = Request::fromArrays('POST', '/api/v1/recordings', array(
        'survey_id' => 'tampered',
        'subject' => 'attacker',
    ), array(), array('HTTP_AUTHORIZATION' => 'Bearer ' . $token));
    $grant = (new AuthGuard(new Config()))->authorize($request);
    assertSame('123', $grant['survey_id']);
    assertSame(responseSubject(), $grant['subject'], 'Only the signed subject identifies the respondent.');
    assertTrue(!isset($grant['identity']) && !isset($grant['respondent_id']), 'Grants carry no readable identity.');
    assertSame('rec_saved_reference', $grant['previous_file_reference']);

    $bodyRequest = Request::fromArrays('POST', '/api/v1/recordings', array('upload_token' => $token));
    assertThrows(fn () => (new AuthGuard(new Config()))->authorize($bodyRequest), HttpException::class, 'UNAUTHORIZED');

});

test('grants without version 2 and expired grants are rejected', function () use ($secret): void {
    $bearer = fn (string $token) => Request::fromArrays('POST', '/', array(), array(), array('HTTP_AUTHORIZATION' => 'Bearer ' . $token));
    $base = array('iss' => 'MediaRecordingQuestion', 'exp' => time() + 600, 'sid' => '123', 'qid' => '456', 'qcode' => 'A1', 'med' => 'audio');
    foreach (array($base, $base + array('ver' => 1)) as $claims) {
        assertThrows(
            fn () => (new AuthGuard(new Config()))->authorize($bearer(signedGrant($claims, $secret))),
            HttpException::class,
            'UNAUTHORIZED'
        );
    }

    $expired = $base + array('ver' => 2);
    $expired['exp'] = time() - 100;
    assertThrows(
        fn () => (new AuthGuard(new Config()))->authorize($bearer(signedGrant($expired, $secret))),
        HttpException::class,
        'UPLOAD_GRANT_EXPIRED'
    );

    // A grant that would live longer than a day is refused, whatever the plugin issued.
    $tooLong = $base + array('ver' => 2, 'iat' => time(), 'jti' => 'grant_long_1', 'sub' => responseSubject());
    $tooLong['exp'] = time() + AuthGuard::MAX_GRANT_LIFETIME_SECONDS + 60;
    assertThrows(
        fn () => (new AuthGuard(new Config()))->authorize($bearer(signedGrant($tooLong, $secret))),
        HttpException::class,
        'UNAUTHORIZED'
    );
});
