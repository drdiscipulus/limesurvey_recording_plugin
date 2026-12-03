<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Byte counts for people, in decimal units (1 KB = 1000 bytes, 1 MB =
 * 1000 KB, 1 GB = 1000 MB) everywhere in the plugin, because the operator
 * setting MEDIA_RECORDING_MIN_FREE_GB and disk tools such as `df -h --si`
 * use the same units. Internal limits stay in bytes.
 */
class MediaRecordingQuestion_ByteFormat
{
    public const KILOBYTE = 1000;
    public const MEGABYTE = 1000000;
    public const GIGABYTE = 1000000000;

    /**
     * Size of a file: "24 KB", "1.5 MB" or "2.1 GB".
     *
     * @param int $bytes
     *
     * @return string
     */
    public static function size($bytes)
    {
        $bytes = max(0, (int) $bytes);
        if ($bytes >= self::GIGABYTE) {
            return self::gigabytes($bytes);
        }
        if ($bytes >= self::MEGABYTE) {
            return number_format($bytes / self::MEGABYTE, 1, '.', '') . ' MB';
        }

        return (int) ceil($bytes / self::KILOBYTE) . ' KB';
    }

    /**
     * Whole megabytes, rounded up so a limit is never understated: "58 MB".
     *
     * @param int $bytes
     *
     * @return string
     */
    public static function megabytesRoundedUp($bytes)
    {
        return (int) ceil(max(0, (int) $bytes) / self::MEGABYTE) . ' MB';
    }

    /**
     * Gigabytes with one decimal: "4.2 GB" (free disk space, thresholds).
     *
     * @param int $bytes
     *
     * @return string
     */
    public static function gigabytes($bytes)
    {
        return number_format(max(0, (int) $bytes) / self::GIGABYTE, 1, '.', '') . ' GB';
    }
}
