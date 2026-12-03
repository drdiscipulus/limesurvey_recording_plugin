<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Config;
use MediaRecordingUpload\Http\Request;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Security\AuthGuard;
use MediaRecordingUpload\Service\UploadValidator;

/*
 * Duration caps, size limits and the storage status.
 * Registered with test(); tests/run.php runs them.
 */
test('duration caps and derived size limits are enforced per signed preset', function () use ($temporaryRoot, $secret): void {
    $limits = new \MediaRecordingUpload\Service\RecordingLimits();
    // Defaults: one cap of 300 s, size = cap x rate / 8 x 1.25 + 1 MiB.
    assertSame(300, $limits->maxDurationSeconds(), 'One cap for every preset.');
    assertSame(array(3298576, 7048576, 26736076, 120486076), array(
        $limits->maxBytes('audio', 'standard'), $limits->maxBytes('audio', 'high'),
        $limits->maxBytes('video', 'standard'), $limits->maxBytes('video', 'high'),
    ));
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', '120');
    assertSame(48823576, $limits->maxBytes('video', 'high'), 'Operators set minutes; the size follows.');
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', null);
    assertSame(7048576, (new \MediaRecordingUpload\Service\UploadSizeLimits())->maxBytes('audio'), 'The media limit is the limit of its largest preset.');

    // The signed preset reaches the validator; longer or larger uploads are refused.
    $bearer = fn (array $claims) => Request::fromArrays('POST', '/', array(), array(), array('HTTP_AUTHORIZATION' => 'Bearer ' . signedGrant($claims + array(
        'iss' => 'MediaRecordingQuestion', 'ver' => 2, 'iat' => time(), 'exp' => time() + 600, 'jti' => 'grant_cap_' . bin2hex(random_bytes(4)),
        'sid' => '123', 'qid' => '456', 'qcode' => 'A1', 'sub' => responseSubject(),
    ), $secret)));
    $guard = new AuthGuard(new Config());
    $videoHigh = $guard->authorize($bearer(array('med' => 'video', 'qp' => 'high')));
    assertSame('high', $videoHigh['quality_preset']);
    assertSame('standard', $guard->authorize($bearer(array('med' => 'audio')))['quality_preset'], 'Grants without a preset count as Standard.');
    assertSame('standard', $guard->authorize($bearer(array('med' => 'audio', 'qp' => 'ultra')))['quality_preset']);

    $path = $temporaryRoot . DIRECTORY_SEPARATOR . 'cap.webm';
    webmFixture($path);
    $upload = function (array $grant, string $durationMs) use ($path): array {
        copy($path, $path . '.tmp');
        $request = Request::fromArrays('POST', '/', array('duration_ms' => $durationMs), array('file' => array(
            'name' => 'r.webm', 'type' => $grant['media_type'] . '/webm', 'tmp_name' => $path . '.tmp', 'error' => 0,
        )), array('CONTENT_TYPE' => 'multipart/form-data', 'HTTP_IDEMPOTENCY_KEY' => 'attempt_cap_' . bin2hex(random_bytes(4))));
        return (new UploadValidator(new Config()))->validateUploadRequest($request, $grant);
    };
    assertSame('high', $upload($videoHigh, '303000')['quality_preset'], '300 s plus tolerance passes.');
    assertThrows(fn () => $upload($videoHigh, '303001'), HttpException::class, 'RECORDING_TOO_LONG');
    $videoStandard = $videoHigh;
    $videoStandard['quality_preset'] = 'standard';
    assertSame('standard', $upload($videoStandard, '300000')['quality_preset'], 'Video Standard allows 5 minutes.');

    env('MEDIA_RECORDING_VIDEO_STANDARD_KBPS', '100');
    env('MEDIA_RECORDING_AUDIO_STANDARD_KBPS', '16');
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', '10');
    // 10 s x 116 kbit/s / 8 x 1.25 + 1 MiB is just above 1 MiB: a 2 MiB file is refused for Video Standard.
    file_put_contents($path, "\x1A\x45\xDF\xA3" . str_repeat("\0", 2 * 1048576));
    assertThrows(fn () => $upload($videoStandard, '5000'), HttpException::class, 'FILE_TOO_LARGE');
    // /health warns when PHP accepts less than the caps need (here: a cap that needs more than PHP allows).
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', '3600');
    env('MEDIA_RECORDING_VIDEO_STANDARD_KBPS', '20000');
    $warnings = (new \MediaRecordingUpload\Service\UploadSizeLimits())->warnings();
    assertTrue(count(array_filter($warnings, fn ($warning) => strpos($warning, 'Video standard recordings of up to 3600 s') === 0)) === 1, 'Too small PHP limits are reported.');
    foreach (array('MEDIA_RECORDING_VIDEO_STANDARD_KBPS', 'MEDIA_RECORDING_AUDIO_STANDARD_KBPS', 'MEDIA_RECORDING_MAX_DURATION_SECONDS') as $name) {
        env($name, null);
    }
    webmFixture($path);
});

test('storage status pauses below the threshold and is full below the hard reserve', function (): void {
    $gb = 1000 * 1000 * 1000;
    $status = fn ($free) => (new \MediaRecordingUpload\Service\StorageStatus(new Config(), fn () => $free))->read();
    env('MEDIA_RECORDING_MIN_FREE_GB', null);
    env('MEDIA_RECORDING_MIN_FREE_BYTES', null);
    assertSame('ok', $status(6 * $gb)['state'], 'Default pause threshold is 5 GB.');
    assertSame('paused', $status(4 * $gb)['state']);
    assertSame(5 * $gb, $status(4 * $gb)['pause_below_bytes']);
    assertSame('full', $status(1073741823)['state'], 'Default hard reserve is 1 GiB.');
    assertSame('unknown', $status(false)['state']);
    env('MEDIA_RECORDING_MIN_FREE_GB', '0.5');
    env('MEDIA_RECORDING_MIN_FREE_BYTES', '0');
    assertSame('paused', $status(400 * 1000 * 1000)['state'], 'Decimal thresholds work.');
    assertSame('ok', $status(600 * 1000 * 1000)['state']);
    env('MEDIA_RECORDING_MIN_FREE_GB', '0');
    assertSame('ok', $status(1)['state'], 'Both thresholds 0: never paused or full.');
    env('MEDIA_RECORDING_MIN_FREE_GB', '1');
    env('MEDIA_RECORDING_MIN_FREE_BYTES', (string) (3 * $gb));
    assertSame(3 * $gb, $status(2 * $gb)['pause_below_bytes'], 'The pause threshold never lies below the hard reserve.');
    assertSame('full', $status(2 * $gb)['state']);
    env('MEDIA_RECORDING_MIN_FREE_GB', 'lots');
    assertSame(5 * $gb, (new Config())->getPauseFreeBytes(), 'Invalid values fall back to 5 GB.');
    env('MEDIA_RECORDING_MIN_FREE_GB', null);
    env('MEDIA_RECORDING_MIN_FREE_BYTES', '0'); // the suite's setting, see the top
});
