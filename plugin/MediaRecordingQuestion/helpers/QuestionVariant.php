<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Supported recording variants and how a question selects one.
 *
 * A recording question is a Short free text question that records, chosen in
 * one of two ways that behave identically:
 * - the question type "Audio recording" / "Video recording" (the plugin's
 *   question themes extending Short free text), offered by the classic editor;
 * - LimeSurvey's own Short free text question with the plugin attribute
 *   "Record the answer" (mrq_recording) set to audio or video, the only way in
 *   LimeSurvey 7's new editor, which cannot edit custom question themes.
 * The answer is stored as an ordinary text answer either way.
 */
class MediaRecordingQuestion_QuestionVariant
{
    public const AUDIO = 'audiorecording';
    public const VIDEO = 'videorecording';

    /** The plugin attribute that turns a Short free text question into a recording question. */
    public const MARKER_ATTRIBUTE = 'mrq_recording';

    /** LimeSurvey's own theme of the Short free text question type. */
    public const CORE_THEME = 'shortfreetext';

    /** The plugin's question themes (question types in the classic editor). */
    public const THEME_AUDIO = 'mediarecording_audio';
    public const THEME_VIDEO = 'mediarecording_video';

    /** @return array<string,string> theme name => variant */
    public static function themes()
    {
        return array(self::THEME_AUDIO => self::AUDIO, self::THEME_VIDEO => self::VIDEO);
    }

    /**
     * Variant fixed by one of the plugin's question themes, or null.
     *
     * @param string $type question type
     * @param string $themeName
     *
     * @return string|null
     */
    public static function fromTheme($type, $themeName)
    {
        $themes = self::themes();
        $themeName = trim((string) $themeName);

        return (string) $type === 'S' && isset($themes[$themeName]) ? $themes[$themeName] : null;
    }

    /**
     * Variant of a question: its question theme decides, otherwise "Record the
     * answer" on a core Short free text question. The theme wins over a marker
     * value left from before the type was chosen, so the two cannot disagree.
     *
     * @param string $type question type
     * @param string $themeName
     * @param mixed $marker value of the marker attribute
     *
     * @return string|null
     */
    public static function resolve($type, $themeName, $marker)
    {
        $fromTheme = self::fromTheme($type, $themeName);

        return $fromTheme !== null ? $fromTheme : self::fromMarker($type, $themeName, $marker);
    }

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
