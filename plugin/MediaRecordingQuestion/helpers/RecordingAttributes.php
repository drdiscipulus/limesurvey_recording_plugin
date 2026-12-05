<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Per-question recording settings: question attributes the plugin adds to
 * LimeSurvey's Short free text type (newQuestionAttributes). LimeSurvey's
 * classic and new editor both show them, grouped by category. Authors choose
 * whether and what to record, duration, re-recording, quality preset
 * (QualityPresets) and the technical check; everything else is fixed.
 */
class MediaRecordingQuestion_RecordingAttributes
{
    public const MARKER = 'mrq_recording';

    /**
     * @return array<string,array> name => definition (English texts)
     */
    public static function definitions()
    {
        return array(
            self::MARKER => array(
                'category' => 'Recording', 'sortorder' => 1, 'inputtype' => 'singleselect', 'default' => '',
                'options' => array('' => 'Off (text answer)', 'audio' => 'Audio recording', 'video' => 'Video recording'),
                'caption' => 'Record the answer',
                'help' => 'Turns this Short free text question into an audio or video recording question. Respondents record in the browser; the answer stores a reference to the saved file.',
            ),
            'mrq_max_duration_seconds' => array(
                'category' => 'Recording', 'sortorder' => 20, 'inputtype' => 'integer', 'default' => '',
                'caption' => 'Max duration (seconds)',
                'help' => 'Maximum recording duration before the recorder stops automatically. Empty: 120 seconds for audio, 180 for video.',
            ),
            'mrq_min_duration_seconds' => array(
                'category' => 'Recording', 'sortorder' => 25, 'inputtype' => 'integer', 'default' => '',
                'caption' => 'Min duration (seconds)',
                'help' => 'Takes shorter than this cannot be saved; respondents are asked to record a longer answer. Empty: no minimum. At most the maximum duration.',
            ),
            'mrq_allow_rerecord' => array(
                // Switches need their options: without them LimeSurvey's new editor
                // shows neither value selected (core switches list No/Yes the same way).
                'category' => 'Recording', 'sortorder' => 30, 'inputtype' => 'switch', 'default' => '1',
                'options' => array('0' => 'No', '1' => 'Yes'),
                'caption' => 'Allow re-record',
                'help' => 'Allow the respondent to discard a completed recording and record again.',
            ),
            MediaRecordingQuestion_QualityPresets::ATTRIBUTE => array(
                'category' => 'Recording', 'sortorder' => 40, 'inputtype' => 'singleselect', 'default' => 'standard',
                'options' => array('standard' => 'Standard', 'high' => 'High'),
                'caption' => 'Quality',
                'help' => 'Standard suits transcription (for example with Whisper) and viewing. High is only for analysis: audio without browser noise suppression, echo cancellation and gain control for acoustic voice analysis (Praat, openSMILE), so recordings from noisy rooms sound worse than Standard; video in 720p at 30 fps for facial expression analysis (face frontal, light from the front, best 1-2 minutes, larger files).',
            ),
            'mrq_technical_check' => array(
                'category' => 'Technical check', 'sortorder' => 200, 'inputtype' => 'switch', 'default' => '0',
                'options' => array('0' => 'No', '1' => 'Yes'),
                'caption' => 'Use as technical check',
                'help' => 'Place this question at the start of the survey. Respondents continue only after a saved recording of at least 3 seconds with audible sound. After a proven technical failure they can end the study and are screened out.',
            ),
            'mrq_screenout_url' => array(
                'category' => 'Technical check', 'sortorder' => 220, 'inputtype' => 'text', 'default' => '',
                'caption' => 'Screen-out URL',
                'help' => 'Respondents who end the study after a technical failure are redirected here, for example to a panel screen-out link. Supports the same placeholders as the survey end URL. Leave empty to show a closing message instead.',
            ),
        );
    }

    /**
     * Definitions for LimeSurvey's newQuestionAttributes event: Short free
     * text only, texts translated into the current admin language.
     *
     * @param callable(string):string $translate
     * @param string $retentionNotice appended to the help of "Record the answer"
     *   (empty: not shown, e.g. on survey pages)
     * @param string $retentionCaption replaces the caption of "Record the answer"
     *   (the new editor shows captions but no help texts)
     *
     * @return array
     */
    public static function forLimeSurvey(callable $translate, $retentionNotice = '', $retentionCaption = '')
    {
        $attributes = array();
        foreach (self::definitions() as $name => $definition) {
            $attribute = $definition;
            $attribute['types'] = 'S';
            foreach (array('category', 'caption', 'help') as $key) {
                $attribute[$key] = call_user_func($translate, $definition[$key]);
            }
            if (isset($definition['options'])) {
                $attribute['options'] = array_map($translate, $definition['options']);
            }
            if ($name === 'mrq_max_duration_seconds') {
                $attribute['help'] .= ' ' . sprintf(
                    call_user_func($translate, 'On this server at most %d seconds; longer values are shortened.'),
                    MediaRecordingQuestion_QualityPresets::maxDurationCap()
                );
            }
            if ($retentionNotice !== '' && $name === MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE) {
                $attribute['help'] .= ' ' . $retentionNotice;
            }
            if ($retentionCaption !== '' && $name === MediaRecordingQuestion_QuestionVariant::MARKER_ATTRIBUTE) {
                $attribute['caption'] = $retentionCaption;
            }
            $attributes[$name] = $attribute;
        }

        return $attributes;
    }
}
