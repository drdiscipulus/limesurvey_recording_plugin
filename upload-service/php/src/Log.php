<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

namespace MediaRecordingUpload;

/**
 * One line in PHP's error log (the web server log in the container):
 *
 *   [MediaRecordingUpload] admin action=list survey=123 user=7 recordings=2
 *
 * A fixed prefix and key=value fields, so operators can grep and parse the
 * lines. Callers pass only codes, IDs and counts: never grants, secrets,
 * identities, file names or ffmpeg output.
 */
final class Log
{
    private const PREFIX = '[MediaRecordingUpload]';

    /** @param array<string,scalar> $fields appended as key=value in this order */
    public static function event(string $event, array $fields = array()): void
    {
        $line = self::PREFIX . ' ' . $event;
        foreach ($fields as $key => $value) {
            $line .= ' ' . $key . '=' . (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        }
        error_log($line);
    }
}
