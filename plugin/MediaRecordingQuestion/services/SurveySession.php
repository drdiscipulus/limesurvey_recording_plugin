<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Read access to LimeSurvey's runtime survey session: the trusted source for
 * response IDs, already loaded answers and the active survey of a POST.
 * Request parameters are never trusted for any of these values.
 */
class MediaRecordingQuestion_SurveySession
{
    public const SUBJECT_KEY = '_mediaRecordingSubject';

    /**
     * The runtime session of one survey, or an empty array.
     *
     * @param int $surveyId
     *
     * @return array
     */
    public function read($surveyId)
    {
        if ($surveyId <= 0 || !class_exists('Yii')) {
            return array();
        }

        $session = Yii::app()->session;
        $key = $this->key($surveyId);
        $surveySession = isset($session[$key]) ? $session[$key] : null;

        return is_array($surveySession) ? $surveySession : array();
    }

    /** LimeSurvey 7 keeps the running response in this session key; it exposes no API for it. */
    public function key($surveyId)
    {
        return 'responses_' . (int) $surveyId;
    }

    /** The opaque recording subject persisted in this survey session. */
    public function subject($surveyId)
    {
        $surveySession = $this->read($surveyId);

        return isset($surveySession[self::SUBJECT_KEY]) ? (string) $surveySession[self::SUBJECT_KEY] : '';
    }

    public function storeSubject($surveyId, $subject)
    {
        $surveySession = $this->read($surveyId);
        $surveySession[self::SUBJECT_KEY] = (string) $subject;
        Yii::app()->session[$this->key($surveyId)] = $surveySession;
    }

    /** LimeSurvey's response ID, or '' before the first answer is saved. */
    public function responseId($surveyId)
    {
        $surveySession = $this->read((int) $surveyId);
        $responseId = isset($surveySession['srid']) ? trim((string) $surveySession['srid']) : '';

        return ctype_digit($responseId) && (int) $responseId > 0 ? (string) (int) $responseId : '';
    }

    /**
     * Raw answer LimeSurvey holds for a top-level question, without validation.
     *
     * @param int $surveyId
     * @param int $groupId
     * @param int $questionId
     *
     * @return string
     */
    public function storedAnswer($surveyId, $groupId, $questionId)
    {
        $fieldName = $this->fieldName($surveyId, $groupId, $questionId);
        $surveySession = $this->read((int) $surveyId);

        if ($fieldName === '' || !array_key_exists($fieldName, $surveySession)) {
            return '';
        }

        return is_scalar($surveySession[$fieldName]) ? trim((string) $surveySession[$fieldName]) : '';
    }

    /**
     * A previously loaded recording answer; see
     * SignedFileReference::isValidPostedValue() for its use.
     *
     * @return string
     */
    public function storedRecordingReference($surveyId, $groupId, $questionId)
    {
        $value = $this->storedAnswer($surveyId, $groupId, $questionId);

        return MediaRecordingQuestion_SignedFileReference::isPlausibleReference($value) ? $value : '';
    }

    /**
     * LimeSurvey's native answer field name (`Q<qid>`).
     *
     * @return string
     */
    public function fieldName($surveyId, $groupId, $questionId)
    {
        if ($surveyId <= 0 || $groupId <= 0 || $questionId <= 0) {
            return '';
        }

        $question = new Question();
        $question->sid = (int) $surveyId;
        $question->gid = (int) $groupId;
        $question->qid = (int) $questionId;
        $question->parent_qid = 0;

        return $question->getBasicFieldName();
    }

    /**
     * The survey a POST belongs to, established only through an active
     * survey session (never through respondent-controlled sid parameters).
     *
     * @param array $posted
     *
     * @return int 0 when no single active survey matches
     */
    public function postedSurveyId(array $posted)
    {
        if (!class_exists('Yii')) {
            return 0;
        }

        foreach (array(Yii::app()->getConfig('surveyid'), Yii::app()->getConfig('surveyID')) as $candidate) {
            if (ctype_digit(trim((string) $candidate)) && (int) $candidate > 0 && $this->read((int) $candidate) !== array()) {
                return (int) $candidate;
            }
        }

        $surveyIds = array();
        foreach (array_keys($posted) as $fieldName) {
            $surveyId = $this->surveyIdOfField((string) $fieldName);
            if ($surveyId > 0) {
                $surveyIds[$surveyId] = true;
            }
        }

        return count($surveyIds) === 1 ? (int) key($surveyIds) : 0;
    }

    /** Active survey owning a native answer field name, or 0. */
    private function surveyIdOfField($fieldName)
    {
        // LS7 fields omit the survey ID: resolve ownership through the question model.
        if (preg_match('/\AQ([1-9][0-9]*)\z/', $fieldName, $matches)) {
            $question = Question::model()->findByAttributes(array('qid' => (int) $matches[1], 'parent_qid' => 0));
            if ($question && $this->read((int) $question->sid) !== array()
                && $this->fieldName($question->sid, $question->gid, $question->qid) === $fieldName) {
                return (int) $question->sid;
            }
        }
        if (preg_match('/\A([1-9][0-9]*)X[1-9][0-9]*X[1-9][0-9]*\z/', $fieldName, $matches)
            && $this->read((int) $matches[1]) !== array()) {
            return (int) $matches[1];
        }

        return 0;
    }
}
