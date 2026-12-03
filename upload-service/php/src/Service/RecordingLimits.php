<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload\Service;

/**
 * Duration caps and size limits per quality preset, so operators configure
 * minutes instead of megabytes. The numbers follow the plugin's
 * QualityPresets and read the same MEDIA_RECORDING_* variables; set them to
 * the same values in the LimeSurvey and the upload-service container.
 *
 *   size limit = duration cap x preset bit rate / 8 x 1.25 + 1 MiB
 *
 * Defaults: one cap of 300 s (MEDIA_RECORDING_MAX_DURATION_SECONDS) for all
 * presets; bit rates 48 / 128 kbit/s audio, 500 / 2500 kbit/s video plus
 * 48 kbit/s sound. Resulting ceilings: Audio Standard 3.3 MB, Audio High
 * 7.0 MB, Video Standard 26.7 MB, Video High 120.5 MB per upload.
 */
class RecordingLimits
{
    public const PRESETS = array('standard', 'high');
    public const SAFETY_FACTOR = 1.25;
    public const OVERHEAD_BYTES = 1048576;
    /** Reported durations may exceed the cap by this much (timer granularity, encoder flush). */
    public const DURATION_TOLERANCE_MS = 3000;

    public static function isPreset(string $preset): bool
    {
        return in_array($preset, self::PRESETS, true);
    }

    public function bitsPerSecond(string $media, string $preset): int
    {
        $audioStandard = self::env('MEDIA_RECORDING_AUDIO_STANDARD_KBPS', 48, 16, 510) * 1000;
        if ($media === 'video') {
            $video = $preset === 'high'
                ? self::env('MEDIA_RECORDING_VIDEO_HIGH_KBPS', 2500, 100, 20000)
                : self::env('MEDIA_RECORDING_VIDEO_STANDARD_KBPS', 500, 100, 20000);

            return $video * 1000 + $audioStandard;
        }

        return $preset === 'high' ? self::env('MEDIA_RECORDING_AUDIO_HIGH_KBPS', 128, 16, 510) * 1000 : $audioStandard;
    }

    public function maxDurationSeconds(): int
    {
        return self::env('MEDIA_RECORDING_MAX_DURATION_SECONDS', 300, 10, 3600);
    }

    public function maxBytes(string $media, string $preset): int
    {
        return (int) ceil($this->bitsPerSecond($media, $preset) / 8 * $this->maxDurationSeconds() * self::SAFETY_FACTOR)
            + self::OVERHEAD_BYTES;
    }

    /** Largest derived limit of a media type over both presets. */
    public function mediaMaxBytes(string $media): int
    {
        return max($this->maxBytes($media, 'standard'), $this->maxBytes($media, 'high'));
    }

    private static function env(string $name, int $default, int $min, int $max): int
    {
        $value = filter_var(trim((string) getenv($name)), FILTER_VALIDATE_INT);

        return $value !== false && $value >= $min && $value <= $max ? (int) $value : $default;
    }
}
