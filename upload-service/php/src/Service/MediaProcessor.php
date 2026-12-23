<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

use MediaRecordingUpload\Config;
use MediaRecordingUpload\HttpException;
use MediaRecordingUpload\Log;

/**
 * Checks and normalises every upload with ffmpeg before it is stored:
 *
 *   1. remux by stream copy (no re-encoding, so no quality loss): the first
 *      audio and the first video stream only, container metadata, chapters,
 *      attachments, subtitles and data streams dropped (-map_metadata -1,
 *      bit-exact muxing, so a retried upload gives the same bytes);
 *   2. read the real duration from the remuxed file (browsers' WebM files
 *      carry none) and the codecs with ffprobe;
 *   3. refuse files ffmpeg cannot read, unexpected codecs or stream types,
 *      and recordings longer than the duration cap plus tolerance.
 *
 * Hardening: the demuxer is forced to the container detected from the magic
 * bytes (no format probing), only the file protocol is allowed, ffmpeg runs
 * without a shell, as the web server user, with a time limit and an output
 * size limit. ffmpeg's error text is never logged (it may quote metadata).
 */
class MediaProcessor
{
    /** Container (from UploadValidator's MIME type) => [demuxer, muxer]. */
    private const FORMATS = array(
        'webm' => array('matroska', 'webm'),
        'mp4' => array('mov', 'mp4'),
        'ogg' => array('ogg', 'ogg'),
        'wav' => array('wav', 'wav'),
    );
    private const AUDIO_CODECS = array('opus', 'vorbis', 'aac', 'mp3', 'flac', 'pcm_s16le', 'pcm_s24le', 'pcm_s32le', 'pcm_f32le', 'pcm_u8');
    private const VIDEO_CODECS = array('vp8', 'vp9', 'av1', 'h264', 'hevc');

    private const TEMPORARY_PREFIX = 'mrq-media-';
    /** Temporary files older than this belong to a request that was killed. */
    private const TEMPORARY_MAX_AGE_SECONDS = 3600;
    private const EXIT_TIMED_OUT = 124;
    private const EXIT_NOT_STARTED = 127;
    /** Exit codes that say nothing about the recording. */
    private const NOT_RUN_EXITS = array(self::EXIT_TIMED_OUT, self::EXIT_NOT_STARTED);
    /** How long run() waits for output before it checks the process and the time limit. */
    private const POLL_MICROSECONDS = 200000;
    private const READ_CHUNK_BYTES = 65536;
    /** ffprobe's JSON is a few hundred bytes; anything beyond 1 MiB is ignored. */
    private const MAX_STDOUT_BYTES = 1048576;

    /** @var Config */
    private $config;

    /** @var callable(string[] $command, int $timeoutSeconds):array{exit:int, stdout:string} */
    private $runner;

    public function __construct(Config $config, ?callable $runner = null)
    {
        $this->config = $config;
        $this->runner = $runner ?? array(self::class, 'run');
    }

    /**
     * @param array<string,mixed> $request validated upload (UploadValidator)
     *
     * @return array<string,mixed> the request with the remuxed file: tmp_name,
     *   actual_file_size, file_sha256 and duration_ms describe the stored
     *   file; upload_sha256 and reported_duration_ms keep the received values
     */
    public function process(array $request): array
    {
        if (!$this->config->isMediaProcessingEnabled()) {
            return $request;
        }
        $mediaType = (string) $request['media_type'];
        $container = substr((string) $request['mime_type'], strlen($mediaType) + 1);
        if (!isset(self::FORMATS[$container])) {
            throw new HttpException(422, 'INVALID_MEDIA', 'The uploaded file does not contain a supported media container.');
        }
        [$demuxer, $muxer] = self::FORMATS[$container];
        $preset = (string) ($request['quality_preset'] ?? 'standard');
        $limits = new RecordingLimits();
        $maxBytes = (new UploadSizeLimits())->maxBytesForPreset($mediaType, $preset);

        $this->removeStaleFiles();
        $output = $this->temporaryPath();
        try {
            $command = array(
                $this->config->getFfmpegPath(), '-nostdin', '-hide_banner', '-loglevel', 'error', '-threads', '1',
                '-protocol_whitelist', 'file', '-f', $demuxer, '-i', (string) $request['tmp_name'],
                '-map', '0:a:0?',
            );
            if ($mediaType === 'video') {
                $command = array_merge($command, array('-map', '0:v:0?'));
            }
            $command = array_merge($command, array(
                '-c', 'copy', '-map_metadata', '-1', '-map_chapters', '-1', '-fflags', '+bitexact',
                '-fs', (string) ($maxBytes + 1), '-f', $muxer,
            ));
            if ($muxer === 'mp4') {
                $command = array_merge($command, array('-movflags', '+faststart'));
            }
            $command = array_merge($command, array('-y', $output));
            $exit = $this->execute($command)['exit'];
            if ($exit !== 0 || !is_file($output) || filesize($output) === 0) {
                throw $this->remuxFailure($exit, $output, (int) $request['actual_file_size']);
            }
            clearstatcache(true, $output);
            $size = (int) filesize($output);
            if ($size > $maxBytes) {
                throw new HttpException(413, 'FILE_TOO_LARGE', 'The uploaded recording exceeds the configured size limit.');
            }

            $probe = $this->execute(array(
                $this->config->getFfprobePath(), '-v', 'error', '-protocol_whitelist', 'file', '-f', $demuxer,
                '-print_format', 'json', '-show_entries', 'format=duration:stream=codec_type,codec_name', $output,
            ));
            if (in_array($probe['exit'], self::NOT_RUN_EXITS, true)) {
                throw $this->unavailable();
            }
            $info = $probe['exit'] === 0 ? json_decode($probe['stdout'], true) : null;
            if (!is_array($info)) {
                throw $this->unreadable('probe');
            }
            $this->assertStreams($mediaType, is_array($info['streams'] ?? null) ? $info['streams'] : array());
            $seconds = $info['format']['duration'] ?? null;
            if (!is_numeric($seconds) || (float) $seconds <= 0) {
                throw $this->unreadable('duration');
            }
            $durationMs = (int) round((float) $seconds * 1000);
            if ($durationMs > $limits->maxDurationSeconds() * 1000 + RecordingLimits::DURATION_TOLERANCE_MS) {
                throw new HttpException(413, 'RECORDING_TOO_LONG', 'The recording is longer than this server allows.');
            }
        } catch (\Throwable $exception) {
            @unlink($output);
            throw $exception;
        }

        $request['upload_sha256'] = (string) $request['file_sha256'];
        $request['reported_duration_ms'] = (int) $request['duration_ms'];
        $request['tmp_name'] = $output;
        $request['processed_file'] = true;
        $request['actual_file_size'] = $size;
        $request['file_sha256'] = (string) hash_file('sha256', $output);
        $request['duration_ms'] = $durationMs;

        return $request;
    }

    /** Problems for /health when processing is on but ffmpeg is missing. */
    public static function readinessProblems(Config $config): array
    {
        if (!$config->isMediaProcessingEnabled()) {
            return array();
        }
        $problems = array();
        foreach (array('MEDIA_RECORDING_FFMPEG' => $config->getFfmpegPath(), 'MEDIA_RECORDING_FFPROBE' => $config->getFfprobePath()) as $name => $path) {
            if (!is_file($path) || !is_executable($path)) {
                $problems[] = $name . ' does not point to an executable file (or set MEDIA_RECORDING_MEDIA_PROCESSING=0).';
            }
        }

        return $problems;
    }

    private function assertStreams(string $mediaType, array $streams): void
    {
        $audio = 0;
        $video = 0;
        foreach ($streams as $stream) {
            $type = (string) ($stream['codec_type'] ?? '');
            $codec = (string) ($stream['codec_name'] ?? '');
            if ($type === 'audio' && in_array($codec, self::AUDIO_CODECS, true)) {
                $audio++;
            } elseif ($type === 'video' && in_array($codec, self::VIDEO_CODECS, true)) {
                $video++;
            } else {
                throw $this->unreadable('codec');
            }
        }
        if (($mediaType === 'audio' && ($audio !== 1 || $video !== 0)) || ($mediaType === 'video' && $video !== 1)) {
            throw $this->unreadable('streams');
        }
    }

    /** @return array{exit:int, stdout:string} */
    private function execute(array $command): array
    {
        $result = call_user_func($this->runner, $command, $this->config->getFfmpegTimeoutSeconds());

        return array('exit' => (int) ($result['exit'] ?? 1), 'stdout' => (string) ($result['stdout'] ?? ''));
    }

    /**
     * Why the remux produced nothing. Only a file ffmpeg really refused is the
     * recording's fault; the respondent is then told to record again. A busy
     * server or a full disk is not, and the take stays for another try.
     */
    private function remuxFailure(int $exit, string $output, int $size): HttpException
    {
        if (in_array($exit, self::NOT_RUN_EXITS, true)) {
            return $this->unavailable();
        }
        @unlink($output);
        $free = @disk_free_space(dirname($output));
        if ($free !== false && $free < $size + RecordingLimits::OVERHEAD_BYTES) {
            Log::event('media check failed', array('step' => 'temporary space'));

            return new HttpException(507, 'INSUFFICIENT_STORAGE', 'The server has no room to check the recording.');
        }

        return $this->unreadable('remux');
    }

    private function unavailable(): HttpException
    {
        Log::event('media check failed', array('step' => 'not run'));

        return new HttpException(503, 'MEDIA_CHECK_UNAVAILABLE', 'The recording could not be checked in time. Please try again.');
    }

    private function unreadable(string $step): HttpException
    {
        Log::event('media check failed', array('step' => $step));

        return new HttpException(422, 'INVALID_MEDIA', 'The uploaded recording could not be read.');
    }

    /**
     * Files left by killed requests. The cleanup job cannot do this: it runs
     * in a container of its own with another temporary directory.
     */
    private function removeStaleFiles(): void
    {
        foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::TEMPORARY_PREFIX . '*') ?: array() as $path) {
            if (!is_link($path) && (int) @filemtime($path) < time() - self::TEMPORARY_MAX_AGE_SECONDS) {
                @unlink($path);
            }
        }
    }

    private function temporaryPath(): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::TEMPORARY_PREFIX . bin2hex(random_bytes(12));
    }

    /**
     * Run a command without a shell; stderr is discarded. A command that
     * exceeds the time limit is killed and counts as failed.
     *
     * @return array{exit:int, stdout:string}
     */
    public static function run(array $command, int $timeoutSeconds): array
    {
        $process = @proc_open($command, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
        if (!is_resource($process)) {
            return array('exit' => self::EXIT_NOT_STARTED, 'stdout' => '');
        }
        stream_set_blocking($pipes[1], false);
        $stdout = '';
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $read = array($pipes[1]);
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, self::POLL_MICROSECONDS) > 0) {
                $chunk = fread($pipes[1], self::READ_CHUNK_BYTES);
                if (is_string($chunk) && strlen($stdout) < self::MAX_STDOUT_BYTES) {
                    $stdout .= $chunk;
                }
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                proc_close($process);

                return array('exit' => (int) $status['exitcode'], 'stdout' => $stdout);
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                proc_close($process);
                Log::event('media check timed out');

                return array('exit' => self::EXIT_TIMED_OUT, 'stdout' => '');
            }
        }
    }
}
