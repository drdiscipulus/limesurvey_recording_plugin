<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Expected recording size per question against the upload service's limits.
 * A question whose preset and maximum duration would produce files above the
 * limit is pointed out to authors and administrators (classic editor and
 * Recordings page) instead of failing for respondents at upload time.
 */
class MediaRecordingQuestion_SizeCheck
{
    /** Nominal size of a recording at the preset's bit rate for the full duration. */
    public static function expectedBytes($media, $preset, $maxDurationSeconds)
    {
        return (int) ceil(MediaRecordingQuestion_QualityPresets::bitsPerSecond($media, $preset) / 8 * $maxDurationSeconds);
    }

    /**
     * @param array|null $limits array('audio' => bytes, 'video' => bytes)
     *
     * @return array{expectedBytes:int, limitBytes:int}|null null when it fits or the limit is unknown
     */
    public static function problem($media, $preset, $maxDurationSeconds, $limits)
    {
        if (!is_array($limits) || empty($limits[$media])) {
            return null;
        }
        $expected = self::expectedBytes($media, $preset, $maxDurationSeconds);

        return $expected > (int) $limits[$media] ? array('expectedBytes' => $expected, 'limitBytes' => (int) $limits[$media]) : null;
    }

    /** The service's published upload limits (cached, see ServiceHealth); null when unknown. */
    public static function limits(MediaRecordingQuestion_UploadConfiguration $configuration)
    {
        return MediaRecordingQuestion_ServiceHealth::limits(MediaRecordingQuestion_ServiceHealth::payload($configuration));
    }
}
