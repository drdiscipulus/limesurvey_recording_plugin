<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Supported recording variants and how a question selects one.
 *
 * A recording question is LimeSurvey's own Short free text question with the
 * plugin attribute "Record the answer" (mrq_recording) set to audio or video.
 * It keeps LimeSurvey's core question theme, so both the classic and the new
 * editor can edit it, and the answer is stored as an ordinary text answer.
 */
class MediaRecordingQuestion_QuestionVariant
{
    public const AUDIO = 'audiorecording';
    public const VIDEO = 'videorecording';

    /** The plugin attribute that turns a Short free text question into a recording question. */
    public const MARKER_ATTRIBUTE = 'mrq_recording';

    /** LimeSurvey's own theme of the Short free text question type. */
    public const CORE_THEME = 'shortfreetext';

    /**
     * @param mixed $variant
     *
     * @return bool
     */
    public static function isSupported($variant)
    {
        return $variant === self::AUDIO || $variant === self::VIDEO;
    }

    /**
     * Variant chosen by the marker attribute ("audio"/"video"), or null when
     * the question is not a Short free text question with LimeSurvey's own
     * theme or the attribute is off.
     *
     * @param string $type question type
     * @param string $themeName
     * @param mixed $marker value of the marker attribute
     *
     * @return string|null
     */
    public static function fromMarker($type, $themeName, $marker)
    {
        $themeName = trim((string) $themeName);
        if ((string) $type !== 'S' || ($themeName !== '' && $themeName !== self::CORE_THEME)) {
            return null;
        }
        $markers = array('audio' => self::AUDIO, 'video' => self::VIDEO);
        $marker = trim((string) $marker);

        return isset($markers[$marker]) ? $markers[$marker] : null;
    }

    /** @return string audio or video */
    public static function media($variant)
    {
        return $variant === self::VIDEO ? 'video' : 'audio';
    }
}
