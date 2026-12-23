<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;

/*
 * Media check with ffmpeg (MediaProcessor); needs ffmpeg, as in the image.
 * Registered with test(); tests/run.php runs them.
 */
test('media processing remuxes with ffmpeg, measures the duration and refuses unreadable media', function () use ($temporaryRoot): void {
    env('MEDIA_RECORDING_MEDIA_PROCESSING', null);
    $fixtures = dirname(__DIR__, 3) . '/tests/fixtures/media';
    $source = $temporaryRoot . DIRECTORY_SEPARATOR . 'processing-source.webm';
    file_put_contents($source, "\x1A\x45\xDF\xA3source");
    $request = array(
        'media_type' => 'audio', 'mime_type' => 'audio/webm', 'quality_preset' => 'standard', 'tmp_name' => $source,
        'file_sha256' => hash_file('sha256', $source), 'duration_ms' => 4100, 'actual_file_size' => filesize($source),
    );
    // Fake ffmpeg: records the commands, writes the output, answers probes from $probe.
    $commands = array();
    $probe = array('streams' => array(array('codec_type' => 'audio', 'codec_name' => 'opus')), 'format' => array('duration' => '3.960000'));
    $ffmpegExit = 0;
    $runner = function (array $command, int $timeout) use (&$commands, &$probe, &$ffmpegExit): array {
        $commands[] = $command;
        if (basename($command[0]) === 'ffmpeg') {
            if ($ffmpegExit === 0) {
                file_put_contents(end($command), 'remuxed bytes');
            }
            return array('exit' => $ffmpegExit, 'stdout' => '');
        }
        return array('exit' => 0, 'stdout' => json_encode($probe));
    };
    $processor = new \MediaRecordingUpload\Service\MediaProcessor(new Config(), $runner);
    $processed = $processor->process($request);
    assertSame(3960, $processed['duration_ms'], 'The duration comes from the remuxed file.');
    assertSame(4100, $processed['reported_duration_ms'], 'The browser value is kept for reference.');
    assertSame(hash('sha256', 'remuxed bytes'), $processed['file_sha256'], 'The hash describes the stored file.');
    assertSame($request['file_sha256'], $processed['upload_sha256'], 'The received hash is kept.');
    assertSame(13, $processed['actual_file_size']);
    assertTrue($processed['processed_file'] === true && $processed['tmp_name'] !== $source, 'A new temporary file is stored.');
    $remux = implode(' ', $commands[0]);
    foreach (array('-protocol_whitelist file', '-f matroska -i', '-map 0:a:0?', '-c copy', '-map_metadata -1', '-map_chapters -1', '-fflags +bitexact', '-f webm') as $part) {
        assertTrue(strpos($remux, $part) !== false, 'The remux command contains ' . $part);
    }
    assertTrue(strpos($remux, '0:v') === false, 'Audio uploads keep no video stream.');
    assertTrue(strpos(implode(' ', $commands[1]), '-f matroska') !== false, 'The probe also forces the demuxer.');
    unlink($processed['tmp_name']);

    $reject = function (string $code) use ($processor, &$request): void {
        assertThrows(fn () => $processor->process($request), HttpException::class, $code);
    };
    $ffmpegExit = 1;
    $reject('INVALID_MEDIA'); // ffmpeg cannot read the file
    foreach (array(124, 127) as $ffmpegExit) {
        $reject('MEDIA_CHECK_UNAVAILABLE'); // out of time or not started: not the recording's fault, so it can be sent again
    }
    $ffmpegExit = 0;
    $probe = array('streams' => array(array('codec_type' => 'audio', 'codec_name' => 'opus')), 'format' => array());
    $reject('INVALID_MEDIA'); // no duration
    $probe = array('streams' => array(array('codec_type' => 'audio', 'codec_name' => 'speex')), 'format' => array('duration' => '3'));
    $reject('INVALID_MEDIA'); // unexpected codec
    $probe = array('streams' => array(), 'format' => array('duration' => '3'));
    $reject('INVALID_MEDIA'); // no audio stream
    $probe = array('streams' => array(array('codec_type' => 'audio', 'codec_name' => 'opus')), 'format' => array('duration' => '303.001'));
    $reject('RECORDING_TOO_LONG'); // longer than cap plus tolerance
    $probe['format']['duration'] = '303.0';
    unlink($processor->process($request)['tmp_name']);
    $video = array_merge($request, array('media_type' => 'video', 'mime_type' => 'video/webm'));
    $probe = array('streams' => array(array('codec_type' => 'audio', 'codec_name' => 'opus')), 'format' => array('duration' => '3'));
    assertThrows(fn () => $processor->process($video), HttpException::class, 'INVALID_MEDIA');
    $probe['streams'][] = array('codec_type' => 'video', 'codec_name' => 'vp8');
    $commands = array();
    unlink($processor->process($video)['tmp_name']);
    assertTrue(strpos(implode(' ', $commands[0]), '-map 0:v:0?') !== false, 'Video uploads keep one video stream.');
    $mp4 = array_merge($video, array('mime_type' => 'video/mp4'));
    $commands = array();
    unlink($processor->process($mp4)['tmp_name']);
    assertTrue(strpos(implode(' ', $commands[0]), '-f mov -i') !== false && strpos(implode(' ', $commands[0]), '-movflags +faststart') !== false, 'MP4 from Safari is remuxed as MP4.');
    assertSame(array(), glob(sys_get_temp_dir() . '/mrq-media-*') ?: array(), 'No temporary files are left behind.');
    $killed = sys_get_temp_dir() . '/mrq-media-killed';
    $running = sys_get_temp_dir() . '/mrq-media-running';
    touch($killed, time() - 7200);
    touch($running);
    unlink($processor->process($mp4)['tmp_name']);
    assertTrue(!file_exists($killed) && file_exists($running), 'Files of killed requests go, those of running ones stay.');
    unlink($running);

    // Readiness: processing on with a missing ffmpeg is a configuration problem.
    env('MEDIA_RECORDING_FFMPEG', '/nonexistent/ffmpeg');
    assertTrue(count(array_filter((new \MediaRecordingUpload\Readiness(new Config()))->problems(), fn ($p) => strpos($p, 'MEDIA_RECORDING_FFMPEG') === 0)) === 1, 'A missing ffmpeg is reported.');
    env('MEDIA_RECORDING_FFMPEG', null);
    env('MEDIA_RECORDING_MEDIA_PROCESSING', '0');
    assertSame($request, (new \MediaRecordingUpload\Service\MediaProcessor(new Config(), $runner))->process($request), 'Switched off, uploads stay as received.');

    // The real ffmpeg (upload-service image; skipped where it is not installed).
    if (!is_executable('/usr/bin/ffmpeg') || !is_file($fixtures . '/audio.webm')) {
        fwrite(STDOUT, "      (no ffmpeg or fixtures here: real-media checks skipped)\n");
        return;
    }
    env('MEDIA_RECORDING_MEDIA_PROCESSING', null);
    $real = new \MediaRecordingUpload\Service\MediaProcessor(new Config());
    $copy = function (string $name) use ($fixtures, $temporaryRoot): string {
        $path = $temporaryRoot . DIRECTORY_SEPARATOR . 'real-' . $name;
        copy($fixtures . '/' . $name, $path);
        return $path;
    };
    $chrome = $real->process(array_merge($request, array('tmp_name' => $copy('audio.webm'))));
    assertSame(3960, $chrome['duration_ms'], 'Chrome WebM without a duration gets its real duration.');
    $again = $real->process(array_merge($request, array('tmp_name' => $copy('audio.webm'))));
    assertSame($chrome['file_sha256'], $again['file_sha256'], 'The remux is deterministic.');
    $withMetadata = $real->process(array_merge($request, array('tmp_name' => $copy('audio-with-metadata.webm'))));
    $stored = (string) file_get_contents($withMetadata['tmp_name']);
    assertTrue(strpos($stored, 'Participant P123') === false && strpos($stored, 'Jane Doe') === false && preg_match('/Lavf[0-9]/', $stored) === 0, 'Container and stream metadata and the muxer version are dropped.');
    assertTrue(strpos((string) file_get_contents($chrome['tmp_name']), 'Chrome') === false, "The browser's writing-application tag is dropped.");
    $videoResult = $real->process(array_merge($video, array('tmp_name' => $copy('video.webm'))));
    assertTrue($videoResult['duration_ms'] > 3000, 'Chrome video is remuxed.');
    assertThrows(fn () => $real->process(array_merge($request, array('tmp_name' => $copy('corrupt.webm')))), HttpException::class, 'INVALID_MEDIA');
    assertThrows(fn () => $real->process(array_merge($video, array('tmp_name' => $copy('audio.webm')))), HttpException::class, 'INVALID_MEDIA');
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', '10');
    assertThrows(fn () => $real->process(array_merge($request, array('tmp_name' => $copy('audio-15s.webm')))), HttpException::class, 'RECORDING_TOO_LONG');
    env('MEDIA_RECORDING_MAX_DURATION_SECONDS', null);
    foreach (array($chrome, $again, $withMetadata, $videoResult) as $result) {
        unlink($result['tmp_name']);
    }
    env('MEDIA_RECORDING_MEDIA_PROCESSING', '0');
});
