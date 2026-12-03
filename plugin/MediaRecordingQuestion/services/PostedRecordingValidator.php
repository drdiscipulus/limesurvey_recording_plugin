<?php

// SPDX-License-Identifier: GPL-3.0-only

/** Validates posted recording answers without changing request globals or emitting output. */
class MediaRecordingQuestion_PostedRecordingValidator
{
    /** @var MediaRecordingQuestion_QuestionContextResolver */
    private $context;

    public function __construct(MediaRecordingQuestion_QuestionContextResolver $context)
    {
        $this->context = $context;
    }

    /**
     * Only recording fields present in the POST are returned; other fields
     * are untouched. Rejected references become empty answers so LimeSurvey's
     * native mandatory validation applies. A TECHFAIL marker is accepted only
     * on technical-check questions and reported as screenOutQuestionId.
     *
     * @param array<string,mixed> $posted Untrusted native answer fields.
     * @param string $secret
     *
     * @return array{values:array<string,string>, rejectedFields:list<string>, screenOutQuestionId:int}
     */
    public function validate(array $posted, $secret)
    {
        $result = array('values' => array(), 'rejectedFields' => array(), 'screenOutQuestionId' => 0);
        $surveyId = $this->context->session()->postedSurveyId($posted);
        if ($surveyId <= 0 || !class_exists('Question')) {
            return $result;
        }

        foreach ((array) Question::model()->findAllByAttributes(array('sid' => $surveyId)) as $question) {
            if ((int) $question->parent_qid !== 0
                || !MediaRecordingQuestion_QuestionVariant::isSupported($this->context->resolveVariantFromQuestionModel($question))) {
                continue;
            }

            $fieldName = $this->context->session()->fieldName($surveyId, (int) $question->gid, (int) $question->qid);
            if ($fieldName === '' || !array_key_exists($fieldName, $posted)) {
                continue;
            }

            $value = is_scalar($posted[$fieldName]) ? trim((string) $posted[$fieldName]) : '';
            if ($this->isScreenOutMarker($value, (int) $question->qid)) {
                $result['values'][$fieldName] = $value;
                $result['screenOutQuestionId'] = (int) $question->qid;
            } elseif ($this->isValidReference($value, $secret, $surveyId, $question)) {
                // A canonical scalar keeps non-scalar POST values away from LimeSurvey.
                $result['values'][$fieldName] = $value;
            } else {
                $result['values'][$fieldName] = '';
                $result['rejectedFields'][] = $fieldName;
            }
        }

        return $result;
    }

    private function isScreenOutMarker($value, $questionId)
    {
        return MediaRecordingQuestion_TechnicalCheck::isFailureMarker($value)
            && MediaRecordingQuestion_TechnicalCheck::isEnabled($this->context->loadQuestionAttributes($questionId));
    }

    private function isValidReference($value, $secret, $surveyId, $question)
    {
        return MediaRecordingQuestion_SignedFileReference::isValidPostedValue(
            $value,
            $secret,
            $surveyId,
            (int) $question->qid,
            $this->context->responseSubject($surveyId),
            $this->context->session()->storedRecordingReference($surveyId, (int) $question->gid, (int) $question->qid)
        );
    }
}
