<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Recording quality presets. Survey authors only pick Standard or High per
 * question; the numbers are fixed here and can be overridden by the operator
 * through MEDIA_RECORDING_* environment variables (MediaRecordingQuestion_Environment).
 * The upload service computes the same limits in RecordingLimits.php.
 *
 *   Audio Standard  transcription (Whisper) and listening: Opus mono 48 kbit/s,
 *                   echo cancellation, noise suppression and auto gain on
 *   Audio High      acoustic voice analysis (pitch, jitter, shimmer, formants;
 *                   Praat, openSMILE): Opus mono 128 kbit/s, all browser
 *                   processing off, because it alters exactly those features
 *   Video Standard  a real person speaking: 360p, 24 fps, ~500 kbit/s
 *   Video High      facial expression analysis: 720p, 30 fps, ~2.5 Mbit/s
 *   Video audio     always Audio Standard
 */
class MediaRecordingQuestion_QualityPresets
{
    public const STANDARD = 'standard';
    public const HIGH = 'high';
    public const ATTRIBUTE = 'mrq_quality';

    /** Factor on the nominal size for the per-recording file size limit (container overhead, VBR peaks). */
    public const SIZE_SAFETY_FACTOR = 1.25;
    public const SIZE_OVERHEAD_BYTES = 1048576;

    /** Technical-check minimum duration; fixed since presets replaced the per-question setting. */
    public const CHECK_MIN_DURATION_SECONDS = 3;

    /** Default maximum duration per media when the author leaves it empty. */
    public const DEFAULT_MAX_DURATION_SECONDS = array('audio' => 120, 'video' => 180);

    public static function isPreset($value)
    {
        return $value === self::STANDARD || $value === self::HIGH;
    }

    /**
     * Audio capture and encoding of a preset.
     *
     * @return array{preset:string, bitsPerSecond:int, channelCount:int, sampleRateHz:int, echoCancellation:bool, noiseSuppression:bool, autoGainControl:bool}
     */
    public static function audio($preset)
    {
        $high = $preset === self::HIGH;

        return array(
            'preset' => $high ? self::HIGH : self::STANDARD,
            'bitsPerSecond' => self::env($high ? 'MEDIA_RECORDING_AUDIO_HIGH_KBPS' : 'MEDIA_RECORDING_AUDIO_STANDARD_KBPS', $high ? 128 : 48, 16, 510) * 1000,
            'channelCount' => 1,
            'sampleRateHz' => 48000,
            'echoCancellation' => !$high,
            'noiseSuppression' => !$high,
            'autoGainControl' => !$high,
        );
    }

    /**
     * Video capture and encoding of a preset; its sound uses Audio Standard.
     *
     * @return array{preset:string, width:int, height:int, frameRate:int, videoBitsPerSecond:int}
     */
    public static function video($preset)
    {
        $high = $preset === self::HIGH;
        $prefix = $high ? 'MEDIA_RECORDING_VIDEO_HIGH_' : 'MEDIA_RECORDING_VIDEO_STANDARD_';
        $height = self::env($prefix . 'HEIGHT', $high ? 720 : 360, 240, 1080);

        return array(
            'preset' => $high ? self::HIGH : self::STANDARD,
            'width' => (int) (round($height * 16 / 9 / 2) * 2),
            'height' => $height,
            'frameRate' => self::env($prefix . 'FPS', $high ? 30 : 24, 10, 60),
            'videoBitsPerSecond' => self::env($prefix . 'KBPS', $high ? 2500 : 500, 100, 20000) * 1000,
        );
    }

    /**
     * Operator cap for the maximum duration (seconds), the same for every
     * preset: MEDIA_RECORDING_MAX_DURATION_SECONDS, default 300. The upload
     * service reads the same variable and enforces the cap; its size ceiling
     * per upload follows from cap x preset bit rate (maxFileSizeBytes).
     */
    public static function maxDurationCap()
    {
        return self::env('MEDIA_RECORDING_MAX_DURATION_SECONDS', 300, 10, 3600);
    }

    /** Nominal total bit rate of a preset (video plus its sound, or audio alone). */
    public static function bitsPerSecond($media, $preset)
    {
        return $media === 'video'
            ? self::video($preset)['videoBitsPerSecond'] + self::audio(self::STANDARD)['bitsPerSecond']
            : self::audio($preset)['bitsPerSecond'];
    }

    /** Size limit for one recording: duration x bit rate x 1.25 plus 1 MiB container overhead. */
    public static function maxFileSizeBytes($media, $preset, $maxDurationSeconds)
    {
        return (int) ceil(self::bitsPerSecond($media, $preset) / 8 * max(1, (int) $maxDurationSeconds) * self::SIZE_SAFETY_FACTOR) + self::SIZE_OVERHEAD_BYTES;
    }

    /**
     * Preset of a question: its "Quality" attribute, or Standard when the
     * attribute is empty or holds an unknown value.
     *
     * @param array<string,mixed> $attributes question attributes (LimeSurvey's getQuestionAttributes)
     *
     * @return string
     */
    public static function ofQuestion(array $attributes)
    {
        $value = isset($attributes[self::ATTRIBUTE]) ? strtolower(trim((string) $attributes[self::ATTRIBUTE])) : '';

        return self::isPreset($value) ? $value : self::STANDARD;
    }

    /** Operator value from the environment, within bounds, else the default. */
    private static function env($name, $default, $min, $max)
    {
        return MediaRecordingQuestion_Environment::integer($name, $default, $min, $max);
    }
}
