<?php

// SPDX-License-Identifier: GPL-3.0-only

/**
 * Technical-check questions and the screen-out of respondents whose device
 * proved unable to record.
 *
 * The browser only offers "end study" after a proven technical failure and
 * then submits a TECHFAIL marker as the answer. LimeSurvey stores that answer
 * through its normal page submit (creating the response row if needed); the
 * screen-out itself runs when the following page starts rendering. The
 * response therefore keeps the marker and stays incomplete.
 *
 * A forged marker can only screen out the respondent who sends it, so it is
 * accepted without a signature, but only on questions configured as checks.
 */
class MediaRecordingQuestion_TechnicalCheck
{
    public const ATTR_ENABLED = 'mrq_technical_check';
    public const ATTR_SCREENOUT_URL = 'mrq_screenout_url';
    public const FAILURE_MARKER_PATTERN = '/^TECHFAIL:[A-Z_]{2,40}$/';
    public const PENDING_SESSION_PREFIX = 'mrq_screenout_pending_';

    private static $messages = array(
        'en' => 'Thank you for your interest. Unfortunately, your device or browser does not meet a technical requirement of this study, so the study has ended.',
        'de' => 'Vielen Dank für Ihr Interesse. Leider erfüllt Ihr Gerät oder Ihr Browser eine technische Voraussetzung dieser Studie nicht. Die Studie wurde daher beendet.',
    );

    /** @param array<string,mixed> $attributes LimeSurvey question attributes */
    public static function isEnabled(array $attributes)
    {
        return isset($attributes[self::ATTR_ENABLED])
            && in_array($attributes[self::ATTR_ENABLED], array(true, 1, '1', 'Y', 'y', 'true'), true);
    }

    public static function isFailureMarker($value)
    {
        return is_string($value) && preg_match(self::FAILURE_MARKER_PATTERN, $value) === 1;
    }

    public function markPending($surveyId, $questionId)
    {
        Yii::app()->session[self::PENDING_SESSION_PREFIX . (int) $surveyId] = (int) $questionId;
    }

    /** @return int Question ID of a pending screen-out, or 0. */
    public function pendingQuestionId($surveyId)
    {
        $key = self::PENDING_SESSION_PREFIX . (int) $surveyId;

        return isset(Yii::app()->session[$key]) ? (int) Yii::app()->session[$key] : 0;
    }

    public function clearPending($surveyId)
    {
        unset(Yii::app()->session[self::PENDING_SESSION_PREFIX . (int) $surveyId]);
    }

    /**
     * Screen out once LimeSurvey has stored the TECHFAIL answer. The stored
     * answer is re-checked so a stale pending flag can never end a valid
     * session. Before LimeSurvey stores a submitted page ($answerIsStored
     * false) a missing marker only means "not yet", so the flag is kept.
     *
     * @param int $surveyId
     * @param bool $answerIsStored
     */
    public function completePendingScreenOut($surveyId, MediaRecordingQuestion_QuestionContextResolver $context, $answerIsStored)
    {
        $questionId = $surveyId > 0 ? $this->pendingQuestionId($surveyId) : 0;
        $question = $questionId > 0 ? $context->loadQuestionModel($questionId) : null;
        if (!$question) {
            return;
        }

        $storedAnswer = $context->session()->storedAnswer($surveyId, (int) $question->gid, $questionId);
        if (self::isFailureMarker($storedAnswer)) {
            $this->screenOut($surveyId, $context->loadQuestionAttributes($questionId), $context->resolveQuestionLanguage($surveyId));
        } elseif ($answerIsStored) {
            $this->clearPending($surveyId);
        }
    }

    /**
     * End the survey session and redirect to the screen-out URL, or show a
     * closing message. Does not return.
     *
     * @param array<string,mixed> $attributes Attributes of the check question
     */
    private function screenOut($surveyId, array $attributes, $language)
    {
        $surveyId = (int) $surveyId;
        $this->clearPending($surveyId);
        // Placeholders need the live survey session, so resolve before killing it.
        $url = $this->resolveScreenOutUrl($surveyId, $attributes);

        if (function_exists('killSurveySession')) {
            killSurveySession($surveyId);
        }

        if ($url !== '') {
            Yii::app()->getRequest()->redirect($url);
        }

        $message = isset(self::$messages[$language]) ? self::$messages[$language] : self::$messages['en'];
        $controller = Yii::app()->getController();
        if ($controller && method_exists($controller, 'renderExitMessage')) {
            $controller->renderExitMessage($surveyId, 'screenout', array($message));
        }

        echo CHtml::encode($message);
        Yii::app()->end();
    }

    /** @param array<string,mixed> $attributes */
    private function resolveScreenOutUrl($surveyId, array $attributes)
    {
        $url = isset($attributes[self::ATTR_SCREENOUT_URL]) ? trim((string) $attributes[self::ATTR_SCREENOUT_URL]) : '';
        if ($url === '') {
            return '';
        }

        if (function_exists('passthruReplace')) {
            $url = passthruReplace($url, array('sid' => $surveyId));
        }
        if (class_exists('LimeExpressionManager')) {
            $url = trim((string) LimeExpressionManager::ProcessString($url, null, array(), 3, 1, false, false, true));
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $unsafe = class_exists('LSYii_Validators') && LSYii_Validators::isXssUrl($url);

        return in_array($scheme, array('http', 'https'), true) && !$unsafe ? $url : '';
    }
}
