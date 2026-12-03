<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Notices in LimeSurvey's classic question editor: configuration problems of
 * the plugin, the retention period, a shortened maximum duration and a
 * quality/duration combination that exceeds the upload limit. The new editor
 * shows no flash messages; there the caption of "Record the answer" carries
 * the retention period (RecordingAttributes::forLimeSurvey()).
 */
class MediaRecordingQuestion_QuestionEditorNotices
{
    /** @var MediaRecordingQuestion_UploadConfiguration */
    private $configuration;

    /** @var MediaRecordingQuestion_QuestionContextResolver */
    private $resolver;

    /** @var callable(string $text, string $escapeMode):string PluginBase::gT() */
    private $translate;

    public function __construct(
        MediaRecordingQuestion_UploadConfiguration $configuration,
        MediaRecordingQuestion_QuestionContextResolver $resolver,
        callable $translate
    ) {
        $this->configuration = $configuration;
        $this->resolver = $resolver;
        $this->translate = $translate;
    }

    /**
     * Actionable diagnostic, shown only in the question editor. Respondent
     * requests fail closed through an empty upload grant instead.
     */
    public function showConfigurationProblems()
    {
        $problems = $this->configuration->problems();
        if ($problems !== array() && method_exists(Yii::app(), 'setFlashMessage')) {
            Yii::app()->setFlashMessage(
                'MediaRecordingQuestion: ' . implode(' and ', $problems) . ' before collecting recordings.',
                'error'
            );
        }
    }

    /**
     * Classic question editor: keep the quality of questions saved before the
     * presets, and warn when the question's quality preset and maximum
     * duration would produce files above the upload service limit.
     */
    public function showQuestionNotices()
    {
        $questionId = (int) Yii::app()->getRequest()->getParam('questionId', Yii::app()->getRequest()->getParam('qid'));
        $question = $questionId > 0 ? $this->resolver->loadQuestionModel($questionId) : null;
        $variant = $question !== null ? $this->resolver->resolveVariantFromQuestionModel($question) : null;
        if ($variant === null || !method_exists(Yii::app(), 'setFlashMessage')
            || !Permission::model()->hasSurveyPermission((int) $question->sid, 'surveycontent', 'update')) {
            return;
        }
        $media = MediaRecordingQuestion_QuestionVariant::media($variant);
        Yii::app()->setFlashMessage('MediaRecordingQuestion: ' . MediaRecordingQuestion_Retention::notice(
            MediaRecordingQuestion_Retention::days($this->configuration),
            function ($text) {
                return $this->text($text);
            }
        ), 'info');
        $attributes = $this->resolver->loadQuestionAttributes($questionId);
        $preset = MediaRecordingQuestion_QualityPresets::ofQuestion($attributes);
        $durationInfo = MediaRecordingQuestion_QuestionConfigBuilder::effectiveDuration($attributes, $media, $preset);
        $duration = $durationInfo['seconds'];
        if ($durationInfo['clamped']) {
            Yii::app()->setFlashMessage(sprintf(
                $this->text('MediaRecordingQuestion: the maximum duration of %1$d seconds is shortened to %2$d seconds, the limit on this server for this quality.'),
                $durationInfo['requested'],
                $duration
            ), 'warning');
        }
        $problem = MediaRecordingQuestion_SizeCheck::problem($media, $preset, $duration, MediaRecordingQuestion_SizeCheck::limits($this->configuration));
        if ($problem !== null) {
            Yii::app()->setFlashMessage(sprintf(
                $this->text('MediaRecordingQuestion: at this quality a recording of %1$d seconds can reach about %2$s, but the upload limit is %3$s. Shorten the maximum duration, choose Standard, or ask the administrator to raise the upload limits.'),
                $duration,
                MediaRecordingQuestion_ByteFormat::megabytesRoundedUp($problem['expectedBytes']),
                MediaRecordingQuestion_ByteFormat::megabytesRoundedUp($problem['limitBytes'])
            ), 'warning');
        }
    }

    /** Translated plain text (mail bodies, flash messages). */
    private function text($text)
    {
        return (string) call_user_func($this->translate, $text, 'unescaped');
    }
}
