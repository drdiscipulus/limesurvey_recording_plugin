<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Operator configuration of the plugin: MEDIA_RECORDING_* environment
 * variables, the only configuration path (docs/admin/configuration.md).
 *
 * Docker installations set them in the container environment; installations
 * without Docker set them in the web server (Apache SetEnv, php-fpm pool
 * env[...]) and in the systemd unit of the console command, so web requests
 * and cron jobs read the same values.
 */
class MediaRecordingQuestion_Environment
{
    /** @return string the trimmed value, '' when unset */
    public static function string($variable)
    {
        $value = getenv((string) $variable);

        return $value === false ? '' : trim((string) $value);
    }

    /**
     * Whole number within [$min, $max], else $default. Invalid or
     * out-of-range values are ignored rather than clamped, so a typo falls
     * back to a known value.
     *
     * @param string $variable e.g. MEDIA_RECORDING_MAX_DURATION_SECONDS
     * @param int $default
     * @param int $min
     * @param int $max
     *
     * @return int
     */
    public static function integer($variable, $default, $min, $max)
    {
        $value = filter_var(self::string($variable), FILTER_VALIDATE_INT);

        return $value !== false && $value >= $min && $value <= $max ? (int) $value : (int) $default;
    }
}
