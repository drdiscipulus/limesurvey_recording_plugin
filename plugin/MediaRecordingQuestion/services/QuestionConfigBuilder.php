<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Builds the configuration of one recording question for the browser from
 * its context (variant, quality preset), its question attributes and the
 * upload settings. Authors set only duration, re-recording, quality and the
 * technical check; capture and encoding come from QualityPresets.
 */
class MediaRecordingQuestion_QuestionConfigBuilder
{
    public const ATTR_MAX_DURATION_SECONDS = 'mrq_max_duration_seconds';
    public const ATTR_ALLOW_RERECORD = 'mrq_allow_rerecord';
    public const ATTR_MIN_DURATION_SECONDS = 'mrq_min_duration_seconds';

    /** Hard upper bound for the duration field (one hour). */
    public const MAX_DURATION_LIMIT_SECONDS = 3600;

    public const MIME_TYPES = array(
        'audio' => array('audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'),
        'video' => array('video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4'),
    );

    /** @var array Attributes of the question being built. */
    private $attributes = array();

    /**
     * @param array $context Question context from QuestionContextResolver (variant, quality, ...)
     * @param array $attributes LimeSurvey question attributes
     * @param array $upload UploadConfiguration::frontendSettings() plus 'authToken' and optionally 'maxBytes'
     *
     * @return array
     */
    public function build(array $context, array $attributes, array $upload)
    {
        $this->attributes = $attributes;
        $media = $context['variant'] === MediaRecordingQuestion_QuestionVariant::VIDEO ? 'video' : 'audio';
        $preset = isset($context['quality']) && MediaRecordingQuestion_QualityPresets::isPreset($context['quality'])
            ? $context['quality'] : MediaRecordingQuestion_QualityPresets::STANDARD;
        $maxDuration = self::effectiveDuration($attributes, $media, $preset)['seconds'];
        $sizeLimit = MediaRecordingQuestion_QualityPresets::maxFileSizeBytes($media, $preset, $maxDuration);
        if (!empty($upload['maxBytes'])) {
            // The upload service would refuse more; the browser then says so before uploading.
            $sizeLimit = min($sizeLimit, (int) $upload['maxBytes']);
        }
        unset($upload['maxBytes']);

        return array(
            'questionId' => (int) $context['questionId'],
            'surveyId' => (int) $context['surveyId'],
            'questionCode' => (string) $context['questionCode'],
            'variant' => $context['variant'],
            'quality' => $preset,
            'required' => !empty($context['required']),
            'technicalCheck' => array(
                'enabled' => MediaRecordingQuestion_TechnicalCheck::isEnabled($attributes),
                'minDurationSeconds' => MediaRecordingQuestion_QualityPresets::CHECK_MIN_DURATION_SECONDS,
            ),
            'allowReRecord' => $this->readBoolean(self::ATTR_ALLOW_RERECORD, true),
            'ui' => array(
                'showStatus' => true,
                'showTimer' => true,
                'questionLanguage' => (string) $context['questionLanguage'],
            ),
            'constraints' => array(
                'maxDurationSeconds' => $maxDuration,
                'minDurationSeconds' => self::minDurationSeconds($attributes, $maxDuration),
                'maxFileSizeMB' => (int) ceil($sizeLimit / 1048576),
                'maxFileSizeBytes' => $sizeLimit,
                'allowedMimeTypes' => self::MIME_TYPES[$media],
            ),
            'upload' => array_merge($upload, array('responseSubject' => (string) $context['responseSubject'])),
            'media' => array(
                // The sound of a video uses Audio Standard.
                'audio' => MediaRecordingQuestion_QualityPresets::audio($media === 'video' ? MediaRecordingQuestion_QualityPresets::STANDARD : $preset),
                'video' => $media === 'video' ? $this->video($preset) : array(),
            ),
        );
    }

    /**
     * Minimum duration the author asked for, at most the maximum; 0 for none.
     * Checked in the browser only: the reported duration is the respondent's.
     */
    public static function minDurationSeconds(array $attributes, $maxDuration)
    {
        $value = isset($attributes[self::ATTR_MIN_DURATION_SECONDS]) ? trim((string) $attributes[self::ATTR_MIN_DURATION_SECONDS]) : '';
        $seconds = preg_match('/\A[0-9]{1,5}\z/', $value) ? (int) $value : 0;

        return min($seconds, (int) $maxDuration);
    }

    /** Maximum duration the author asked for: their value, else the media default. */
    public static function maxDurationSeconds(array $attributes, $media)
    {
        $value = isset($attributes[self::ATTR_MAX_DURATION_SECONDS]) ? trim((string) $attributes[self::ATTR_MAX_DURATION_SECONDS]) : '';
        $seconds = preg_match('/\A[0-9]{1,5}\z/', $value) ? (int) $value : 0;

        return $seconds > 0
            ? min($seconds, self::MAX_DURATION_LIMIT_SECONDS)
            : MediaRecordingQuestion_QualityPresets::DEFAULT_MAX_DURATION_SECONDS[$media === 'video' ? 'video' : 'audio'];
    }

    /**
     * The duration actually used: the requested one, limited to the operator
     * cap of the preset (the upload service enforces the same cap).
     *
     * @return array{seconds:int, requested:int, cap:int, clamped:bool}
     */
    public static function effectiveDuration(array $attributes, $media, $preset)
    {
        $requested = self::maxDurationSeconds($attributes, $media);
        $cap = MediaRecordingQuestion_QualityPresets::maxDurationCap();

        return array('seconds' => min($requested, $cap), 'requested' => $requested, 'cap' => $cap, 'clamped' => $requested > $cap);
    }

    private function video($preset)
    {
        $video = MediaRecordingQuestion_QualityPresets::video($preset);
        $video['resolution'] = (string) $video['height'];
        $video['videoBitrateKbps'] = (int) ($video['videoBitsPerSecond'] / 1000);

        return $video;
    }

    private function readBoolean($key, $default)
    {
        if (!array_key_exists($key, $this->attributes) || $this->attributes[$key] === '') {
            return (bool) $default;
        }

        return in_array($this->attributes[$key], array(true, 1, '1', 'Y', 'y', 'true'), true);
    }
}
