<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * The upload service's public status (`GET /health`), read once and shared by
 * everything in the plugin that needs it: size limits (SizeCheck), storage
 * state (StorageGuard) and the retention period (Retention).
 *
 * The payload is cached for 30 seconds in LimeSurvey's cache and for the rest
 * of the request in memory. Thirty seconds keeps the disk pause responsive
 * (participants are admitted again within a minute after space is freed)
 * while a busy survey still asks the service at most twice a minute. An
 * unreachable service is cached as "unknown" for the same time, so it does
 * not slow down every page with the 5-second timeout.
 */
class MediaRecordingQuestion_ServiceHealth
{
    public const CACHE_KEY = 'MediaRecordingQuestion.health';
    public const CACHE_SECONDS = 30;

    /** @var array|null|false payload of this request; false = not read yet */
    private static $payload = false;

    /**
     * Decoded /health payload, or null when the service cannot be reached.
     *
     * @return array|null
     */
    public static function payload(MediaRecordingQuestion_UploadConfiguration $configuration)
    {
        if (self::$payload !== false) {
            return self::$payload;
        }
        $cache = self::cache();
        $cached = $cache !== null ? $cache->get(self::CACHE_KEY) : false;
        if (is_array($cached)) {
            // An empty array stands for "unknown".
            return self::$payload = $cached === array() ? null : $cached;
        }
        $client = new MediaRecordingQuestion_RecordingsClient($configuration->serviceUrl(), function () {
            return ''; // /health needs no grant
        });
        self::$payload = $client->health();
        if ($cache !== null) {
            $cache->set(self::CACHE_KEY, self::$payload !== null ? self::$payload : array(), self::CACHE_SECONDS);
        }

        return self::$payload;
    }

    /** Forget the payload of this request (tests). */
    public static function forget()
    {
        self::$payload = false;
    }

    /**
     * Largest accepted upload per media: array('audio' => bytes, 'video' =>
     * bytes), or null when unknown.
     *
     * @param array|null $payload
     *
     * @return array|null
     */
    public static function limits($payload)
    {
        $limits = is_array($payload) && isset($payload['limits']) && is_array($payload['limits']) ? $payload['limits'] : array();
        if (empty($limits['audio_max_bytes']) || empty($limits['video_max_bytes'])) {
            return null;
        }

        return array('audio' => (int) $limits['audio_max_bytes'], 'video' => (int) $limits['video_max_bytes']);
    }

    /**
     * Free-space state: array(state => ok|paused|full|unknown, free_bytes,
     * pause_below_bytes, reserve_bytes), or null when unknown. The byte values
     * are null when the service answered a proxied request (it hides them).
     *
     * @param array|null $payload
     *
     * @return array|null
     */
    public static function storage($payload)
    {
        if (!is_array($payload) || !isset($payload['storage']['state']) || !is_string($payload['storage']['state'])) {
            return null;
        }
        $storage = $payload['storage'];
        $number = function ($name) use ($storage) {
            return isset($storage[$name]) && is_numeric($storage[$name]) ? (int) $storage[$name] : null;
        };

        return array(
            'state' => $storage['state'],
            'free_bytes' => $number('free_bytes'),
            'pause_below_bytes' => $number('pause_below_bytes'),
            'reserve_bytes' => $number('reserve_bytes'),
        );
    }

    /**
     * Retention period in days (0: no automatic deletion), or null when unknown.
     *
     * @param array|null $payload
     *
     * @return int|null
     */
    public static function retentionDays($payload)
    {
        return is_array($payload) && isset($payload['retention_days']) && is_numeric($payload['retention_days'])
            ? max(0, (int) $payload['retention_days']) : null;
    }

    /** @return CCache|null LimeSurvey's cache component, if there is one */
    private static function cache()
    {
        return class_exists('Yii') && Yii::app() && method_exists(Yii::app(), 'getComponent') && Yii::app()->getComponent('cache')
            ? Yii::app()->cache : null;
    }
}
